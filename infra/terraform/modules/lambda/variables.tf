variable "name" {
  type = string
}

variable "function_name" {
  type = string
}

variable "role_arn" {
  type = string
}

variable "source_path" {
  type = string
}

variable "handler" {
  type    = string
  default = "handler.handler"
}

variable "runtime" {
  type    = string
  default = "nodejs22.x"
}

variable "timeout_seconds" {
  type    = number
  default = 30
}

variable "memory_size" {
  type    = number
  default = 512
}

variable "environment_variables" {
  type    = map(string)
  default = {}
}

variable "reserved_concurrency" {
  type    = number
  default = 5
}

variable "event_source_queue_arn" {
  type    = string
  default = null
}

variable "enable_event_source" {
  type    = bool
  default = false
}

variable "batch_size" {
  type    = number
  default = 10
}

variable "maximum_batching_window_seconds" {
  type    = number
  default = 5
}

variable "maximum_concurrency" {
  type    = number
  default = 2
}

variable "tags" {
  type    = map(string)
  default = {}
}

