variable "name" {
  type = string
}

variable "vpc_id" {
  type = string
}

variable "subnet_ids" {
  type = list(string)
}

variable "security_group_ids" {
  type = list(string)
}

variable "target_port" {
  type    = number
  default = 80
}

variable "certificate_arn" {
  type    = string
  default = null
}

variable "health_check_path" {
  type    = string
  default = "/up"
}

variable "tags" {
  type    = map(string)
  default = {}
}

