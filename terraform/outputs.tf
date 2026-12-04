output "archive_bucket" {
  description = "Use as the target of the archive crypt remote: gcs-archive:<this>"
  value       = google_storage_bucket.archive.name
}

output "rolling_bucket" {
  description = "Use as the target of the rolling crypt remote: gcs-rolling:<this>"
  value       = google_storage_bucket.rolling.name
}

output "service_account_email" {
  description = "Create a JSON key for this account and copy it to the server's flash drive."
  value       = google_service_account.uploader.email
}
