resource "aws_cloudwatch_log_group" "this" {
  for_each = var.log_groups

  name              = "/ltidemo/${var.name}/${each.key}"
  retention_in_days = each.value.retention_in_days

  tags = merge(var.tags, {
    Name      = "/ltidemo/${var.name}/${each.key}"
    ManagedBy = "terraform"
    Project   = "ltidemo"
  })
}

