resource "aws_sns_topic" "alarms" {
  name              = "${var.name}-alarms"
  kms_master_key_id = "alias/aws/sns"

  tags = merge(var.tags, {
    Name      = "${var.name}-alarms"
    ManagedBy = "terraform"
    Project   = "ltidemo"
  })
}

