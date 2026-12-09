variable "name" {
  type = string
}

variable "environment" {
  type = string
}

variable "kms_key_arn" {
  type    = string
  default = null
}

variable "queues" {
  type = map(object({
    visibility_timeout_seconds = number
    message_retention_seconds  = number
    max_receive_count          = number
    long_poll_seconds          = number
  }))
}

variable "tags" {
  type    = map(string)
  default = {}
}

