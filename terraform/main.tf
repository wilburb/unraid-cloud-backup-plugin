terraform {
  required_version = ">= 1.5"

  required_providers {
    google = {
      source  = "hashicorp/google"
      version = ">= 5.30"
    }
    random = {
      source  = "hashicorp/random"
      version = ">= 3.5"
    }
  }
}

provider "google" {
  project = var.project_id
  region  = var.region
}

# The budget API bills its own calls to a "quota project". With a personal login
# none is set by default, so name this project. Only the budget uses this provider.
provider "google" {
  alias                 = "budget"
  project               = var.project_id
  user_project_override = true
  billing_project       = var.project_id
}

resource "random_id" "suffix" {
  byte_length = 3
}

# One bucket per tier. The bucket's default storage class is the tier, so an
# upload can never land in the wrong class because of a missing flag.

resource "google_storage_bucket" "archive" {
  name                        = "${var.name_prefix}-archive-${random_id.suffix.hex}"
  project                     = var.project_id
  location                    = upper(var.region)
  storage_class               = "ARCHIVE"
  uniform_bucket_level_access = true
  public_access_prevention    = "enforced"

  # Soft delete bills deleted objects for the retention window. Turn it off.
  soft_delete_policy {
    retention_duration_seconds = 0
  }

  # With old versions kept, overwriting a file moves the previous copy into the
  # object's history instead of destroying it.
  versioning {
    enabled = var.archive_old_version_days > 0
  }

  # Only replaced (noncurrent) copies are ever removed, and never before they
  # are 365 days old, so no Archive early-deletion charge is paid.
  dynamic "lifecycle_rule" {
    for_each = var.archive_old_version_days > 0 ? [1] : []
    content {
      condition {
        with_state                 = "ARCHIVED"
        days_since_noncurrent_time = var.archive_old_version_days
        age                        = 365
      }
      action {
        type = "Delete"
      }
    }
  }
}

resource "google_storage_bucket" "rolling" {
  name                        = "${var.name_prefix}-rolling-${random_id.suffix.hex}"
  project                     = var.project_id
  location                    = upper(var.region)
  storage_class               = "NEARLINE"
  uniform_bucket_level_access = true
  public_access_prevention    = "enforced"

  soft_delete_policy {
    retention_duration_seconds = 0
  }

  versioning {
    enabled = false
  }

  lifecycle_rule {
    condition {
      age = var.rolling_delete_age_days
    }
    action {
      type = "Delete"
    }
  }
}

resource "google_service_account" "uploader" {
  account_id   = "cloud-backup-uploader"
  display_name = "Unraid Cloud Backup uploader"
  project      = var.project_id
}

# objectAdmin lets rclone list, create, and overwrite. With archive_create_only
# the uploader can list, read, and add objects but cannot overwrite or delete
# them, so a compromised server cannot destroy the archive. See
# docs/rclone-gcs-notes.md ("GCS permissions") before turning it on.
locals {
  archive_roles = var.archive_create_only ? [
    "roles/storage.objectCreator",
    "roles/storage.objectViewer",
  ] : ["roles/storage.objectAdmin"]
}

resource "google_storage_bucket_iam_member" "archive" {
  for_each = toset(local.archive_roles)
  bucket   = google_storage_bucket.archive.name
  role     = each.value
  member   = "serviceAccount:${google_service_account.uploader.email}"
}

resource "google_storage_bucket_iam_member" "rolling_rw" {
  bucket = google_storage_bucket.rolling.name
  role   = "roles/storage.objectAdmin"
  member = "serviceAccount:${google_service_account.uploader.email}"
}

data "google_project" "this" {
  count      = var.billing_account == "" ? 0 : 1
  project_id = var.project_id
}

# Needs the Budget API enabled in the project first:
#   gcloud services enable billingbudgets.googleapis.com --project <project id>
resource "google_billing_budget" "monthly" {
  provider        = google.budget
  count           = var.billing_account == "" ? 0 : 1
  billing_account = var.billing_account
  display_name    = "${var.name_prefix} monthly budget"

  budget_filter {
    projects = ["projects/${data.google_project.this[0].number}"]
  }

  amount {
    specified_amount {
      currency_code = "USD"
      units         = tostring(var.budget_amount_usd)
    }
  }

  threshold_rules {
    threshold_percent = 0.5
  }

  threshold_rules {
    threshold_percent = 1.0
  }
}
