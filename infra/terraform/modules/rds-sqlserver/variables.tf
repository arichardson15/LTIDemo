variable "identifier" {
  type = string
}

variable "subnet_ids" {
  type = list(string)
}

variable "security_group_ids" {
  type = list(string)
}

variable "engine_version" {
  type    = string
  default = "16.00.4165.4.v1"
}

variable "engine" {
  type    = string
  default = "sqlserver-web"

  validation {
    condition     = contains(["sqlserver-web", "sqlserver-standard", "sqlserver-se"], var.engine)
    error_message = "engine must be a supported RDS SQL Server edition."
  }
}

variable "instance_class" {
  type    = string
  default = "db.t3.medium"
}

variable "allocated_storage" {
  type    = number
  default = 100
}

variable "license_model" {
  type    = string
  default = "license-included"
}

variable "backup_retention_period" {
  type    = number
  default = 7
}

variable "deletion_protection" {
  type    = bool
  default = false
}

variable "master_username" {
  type    = string
  default = "reporting_admin"
}

variable "tags" {
  type    = map(string)
  default = {}
}

