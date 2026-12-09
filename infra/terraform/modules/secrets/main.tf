resource "aws_secretsmanager_secret" "this" {
  for_each = var.secret_names

  name                    = "${var.name}/${each.key}"
  description             = "Externally populated LTIDemo ${each.key} secret metadata."
  recovery_window_in_days = var.recovery_window_in_days

  tags = merge(var.tags, {
    Name      = "${var.name}/${each.key}"
    ManagedBy = "terraform"
    Project   = "ltidemo"
  })
}

