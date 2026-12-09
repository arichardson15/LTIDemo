variable "name" {
  type = string
}

variable "secret_names" {
  type = set(string)
}

variable "recovery_window_in_days" {
  type    = number
  default = 30

  validation {
    condition     = var.recovery_window_in_days == 0 || var.recovery_window_in_days >= 7
    error_message = "Secrets Manager recovery_window_in_days must be 0 or at least 7."
  }
}

variable "tags" {
  type    = map(string)
  default = {}
}

