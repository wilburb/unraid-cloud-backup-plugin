variable "project_id" {
  description = "GCP project that will own the buckets."
  type        = string
}

variable "region" {
  description = "Bucket location. Regional buckets are cheapest; pricing defaults assume us-central1."
  type        = string
  default     = "us-central1"
}

variable "name_prefix" {
  description = "Prefix for bucket names. A random suffix is appended because bucket names are global."
  type        = string
  default     = "unraid-cloud-backup"
}

variable "rolling_delete_age_days" {
  description = "Objects in the rolling bucket are deleted at this age. Must be at least 30 (the Nearline minimum) and greater than the plugin's max-age setting."
  type        = number
  default     = 35

  validation {
    condition     = var.rolling_delete_age_days >= 30
    error_message = "Deleting Nearline objects before 30 days incurs early-deletion charges."
  }
}

variable "archive_old_version_days" {
  description = "Keep the previous copies of overwritten files in the archive bucket for this many days after they are replaced (and until they are at least 365 days old). 0 turns this off: an overwrite then destroys the previous copy. Only matters for plans that allow overwriting."
  type        = number
  default     = 0

  validation {
    condition     = var.archive_old_version_days >= 0 && floor(var.archive_old_version_days) == var.archive_old_version_days
    error_message = "Use a whole number of days, or 0 to turn this off."
  }
}

variable "billing_account" {
  description = "Optional billing account ID. When set, a monthly budget alert is created. Enable billingbudgets.googleapis.com in the project first."
  type        = string
  default     = ""
}

variable "budget_amount_usd" {
  description = "Monthly budget for the alert, in USD."
  type        = number
  default     = 10
}

variable "archive_create_only" {
  description = "Grant the uploader create and read only on the archive bucket (no overwrite, no delete). Requires the immutable option on every archive share. Not yet confirmed end to end with rclone."
  type        = bool
  default     = false
}
