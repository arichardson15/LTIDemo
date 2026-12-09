variable "region" {
  type    = string
  default = "us-east-1"
}

variable "state_bucket" {
  type = string
}

variable "enable_application_services" {
  type    = bool
  default = false
}

variable "web_image" {
  type    = string
  default = null

  validation {
    condition     = var.web_image == null || can(regex("^.+@sha256:[0-9a-f]{64}$", var.web_image))
    error_message = "web_image must be null or an immutable image digest."
  }
}

variable "nginx_image" {
  type    = string
  default = null

  validation {
    condition     = var.nginx_image == null || can(regex("^.+@sha256:[0-9a-f]{64}$", var.nginx_image))
    error_message = "nginx_image must be null or an immutable image digest."
  }
}

variable "worker_image" {
  type    = string
  default = null

  validation {
    condition     = var.worker_image == null || can(regex("^.+@sha256:[0-9a-f]{64}$", var.worker_image))
    error_message = "worker_image must be null or an immutable image digest."
  }
}

variable "grading_transport" {
  type    = string
  default = "database"
}

variable "enable_assessment_completion_events" {
  type    = bool
  default = false
}

variable "enable_lambda_function" {
  type    = bool
  default = false
}

variable "enable_lambda_event_source" {
  type    = bool
  default = false
}

variable "migration_task_enabled" {
  type    = bool
  default = false
}

variable "certificate_arn" {
  type    = string
  default = null
}

variable "redis_auth_token" {
  type      = string
  default   = null
  sensitive = true
}

variable "tags" {
  type    = map(string)
  default = {}
}

