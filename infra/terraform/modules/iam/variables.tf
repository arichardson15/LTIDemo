variable "name" {
  type = string
}

variable "secret_arns" {
  type    = set(string)
  default = []
}

variable "worker_secret_arns" {
  type    = set(string)
  default = []
}

variable "queue_arns" {
  type    = set(string)
  default = []
}

variable "log_group_arns" {
  type    = set(string)
  default = []
}

variable "lambda_queue_arns" {
  type    = set(string)
  default = []
}

variable "grading_service_arn" {
  type    = string
  default = null
}

variable "tags" {
  type    = map(string)
  default = {}
}

