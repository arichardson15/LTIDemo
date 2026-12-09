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
  type = string

  validation {
    condition     = can(regex("^.+@sha256:[0-9a-f]{64}$", var.web_image))
    error_message = "Production web_image must be an immutable image digest."
  }
}

variable "nginx_image" {
  type = string

  validation {
    condition     = can(regex("^.+@sha256:[0-9a-f]{64}$", var.nginx_image))
    error_message = "Production nginx_image must be an immutable image digest."
  }
}

variable "worker_image" {
  type = string

  validation {
    condition     = can(regex("^.+@sha256:[0-9a-f]{64}$", var.worker_image))
    error_message = "Production worker_image must be an immutable image digest."
  }
}

variable "certificate_arn" {
  type = string

  validation {
    condition     = can(regex("^arn:aws(-us-gov|-cn)?:acm:[^:]+:[0-9]{12}:certificate/[0-9a-f-]+$", var.certificate_arn))
    error_message = "Production certificate_arn must be an ACM certificate ARN."
  }
}

variable "redis_auth_token" {
  type      = string
  sensitive = true

  validation {
    condition     = length(var.redis_auth_token) >= 16
    error_message = "Production redis_auth_token must contain at least 16 characters."
  }
}

variable "grading_transport" {
  type    = string
  default = "database"

  validation {
    condition     = contains(["database", "sqs"], var.grading_transport)
    error_message = "grading_transport must be database or sqs."
  }
}

variable "enable_assessment_completion_events" {
  type    = bool
  default = false
}
variable "tags" {
  type    = map(string)
  default = {}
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

