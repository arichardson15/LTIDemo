variable "name" {
  type = string
}

variable "cluster_name" {
  type = string
}

variable "application_subnet_ids" {
  type = list(string)
}

variable "security_group_ids" {
  type = list(string)
}

variable "execution_role_arn" {
  type = string
}

variable "worker_execution_role_arn" {
  type    = string
  default = null
}

variable "task_role_arn" {
  type = string
}

variable "log_group_name" {
  type = string
}

variable "nginx_log_group_name" {
  type    = string
  default = null
}

variable "worker_log_group_name" {
  type    = string
  default = null
}

variable "web_image" {
  type    = string
  default = null
}

variable "nginx_image" {
  type    = string
  default = null
}

variable "worker_image" {
  type    = string
  default = null
}

variable "grading_image" {
  type    = string
  default = null
}

variable "web_target_group_arn" {
  type    = string
  default = null
}

variable "worker_security_group_ids" {
  type    = list(string)
  default = []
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

variable "container_environment" {
  type    = list(object({ name = string, value = string }))
  default = []
}

variable "container_secrets" {
  type = list(object({
    name       = string
    value_from = string
  }))
  default = []
}

variable "web_container_secrets" {
  type = list(object({
    name       = string
    value_from = string
  }))
  default = null
}

variable "worker_container_secrets" {
  type = list(object({
    name       = string
    value_from = string
  }))
  default = null
}

variable "enable_application_services" {
  type    = bool
  default = false
}

variable "web_desired_count" {
  type    = number
  default = 2
}

variable "worker_desired_count" {
  type    = number
  default = 1
}

variable "tags" {
  type    = map(string)
  default = {}
}

variable "migration_task_enabled" {
  type    = bool
  default = false
}

variable "cpu" {
  type    = number
  default = 1024
}

variable "memory" {
  type    = number
  default = 2048
}

