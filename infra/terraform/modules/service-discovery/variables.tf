variable "name" {
  type = string
}

variable "vpc_id" {
  type = string
}

variable "service_name" {
  type    = string
  default = "grading"
}

variable "port" {
  type    = number
  default = 8080
}

variable "tags" {
  type    = map(string)
  default = {}
}

