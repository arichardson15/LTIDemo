variable "region" {
  type    = string
  default = "us-east-1"
}

variable "environment" {
  type    = string
  default = "development"
}

variable "state_bucket" {
  type = string
}

variable "state_key" {
  type    = string
  default = "ltidemo/development/terraform.tfstate"
}

variable "availability_zones" {
  type = list(string)

  default = [
    "us-east-1a",
    "us-east-1b",
  ]
}

variable "enable_nat_gateway" {
  type    = bool
  default = true
}

variable "enable_interface_endpoints" {
  type    = bool
  default = true
}

variable "enable_data_services" {
  type    = bool
  default = true
}

variable "enable_application_services" {
  type    = bool
  default = false
}

variable "web_image" {
  type    = string
  default = null

  validation {
    condition = var.web_image == null || can(regex(
      "^.+@sha256:[0-9a-f]{64}$",
      var.web_image,
    ))
    error_message = "web_image must be null or an immutable image digest."
  }
}

variable "nginx_image" {
  type    = string
  default = null

  validation {
    condition = var.nginx_image == null || can(regex(
      "^.+@sha256:[0-9a-f]{64}$",
      var.nginx_image,
    ))
    error_message = "nginx_image must be null or an immutable image digest."
  }
}

variable "worker_image" {
  type    = string
  default = null

  validation {
    condition = var.worker_image == null || can(regex(
      "^.+@sha256:[0-9a-f]{64}$",
      var.worker_image,
    ))
    error_message = "worker_image must be null or an immutable image digest."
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

variable "enable_grading_publisher" {
  type    = bool
  default = false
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

variable "mysql_multi_az" {
  type    = bool
  default = false
}

variable "database_backup_retention_period" {
  type    = number
  default = 1
}

variable "database_deletion_protection" {
  type    = bool
  default = false
}

variable "redis_replicas" {
  type    = number
  default = 0
}

variable "sqlserver_engine" {
  type    = string
  default = "sqlserver-web"
}

variable "tags" {
  type    = map(string)
  default = {}
}

