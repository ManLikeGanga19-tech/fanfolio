# Media storage on Cloudflare R2 (spec "Media and DRM pipeline", M4 plan "Storage").
# Every bucket is private. Browsers only upload, to ingest, through 15-minute pre-signed
# URLs; segments are served through the CDN Worker (M4 PR 5); public images (avatars and
# covers) get a CDN domain only after the scan passes (M4 PR 2).

terraform {
  required_providers {
    cloudflare = {
      source  = "cloudflare/cloudflare"
      version = "~> 5.0"
    }
  }
}

variable "cloudflare_account_id" {
  description = "Cloudflare account that holds the R2 buckets. Set per environment."
  type        = string
}

variable "r2_location" {
  description = "R2 location hint. Hosting region not confirmed yet (CLAUDE.md open decisions): leave null to let Cloudflare choose."
  type        = string
  default     = null
}

variable "app_origins" {
  description = "Origins of the Studio that may upload to the ingest bucket, e.g. https://[domain]."
  type        = list(string)
}

locals {
  media_buckets = {
    ingest        = "fanfolio-${var.environment}-ingest"
    quarantine    = "fanfolio-${var.environment}-quarantine"
    media         = "fanfolio-${var.environment}-media"
    cold          = "fanfolio-${var.environment}-cold"
    public_images = "fanfolio-${var.environment}-public-images"
  }
}

resource "cloudflare_r2_bucket" "media" {
  for_each = local.media_buckets

  account_id = var.cloudflare_account_id
  name       = each.value
  location   = var.r2_location
}

# Browser uploads: PUT parts only, from the Studio's origin, and the ETag each part returns.
resource "cloudflare_r2_bucket_cors" "ingest" {
  account_id  = var.cloudflare_account_id
  bucket_name = cloudflare_r2_bucket.media["ingest"].name

  rules = [{
    id = "studio-uploads"
    allowed = {
      methods = ["PUT"]
      origins = var.app_origins
      headers = ["content-type"]
    }
    expose_headers  = ["ETag"]
    max_age_seconds = 3600
  }]
}

# Unfinished uploads are aborted by the app after a day (media:abort-stale-uploads); this
# rule cleans up anything it misses.
resource "cloudflare_r2_bucket_lifecycle" "ingest" {
  account_id  = var.cloudflare_account_id
  bucket_name = cloudflare_r2_bucket.media["ingest"].name

  rules = [{
    id      = "abort-stale-multipart"
    enabled = true
    conditions = {
      prefix = ""
    }
    abort_multipart_uploads_transition = {
      condition = {
        type    = "Age"
        max_age = 172800
      }
    }
  }]
}

output "media_buckets" {
  value = { for key, bucket in cloudflare_r2_bucket.media : key => bucket.name }
}
