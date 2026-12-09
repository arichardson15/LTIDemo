locals {
  queue_names = { for key, queue in var.queues : key => "${var.name}-${key}" }
}

resource "aws_sqs_queue" "dlq" {
  for_each = var.queues

  name                      = "${local.queue_names[each.key]}-dlq"
  message_retention_seconds = max(each.value.message_retention_seconds, 1209600)
  sqs_managed_sse_enabled   = var.kms_key_arn == null
  kms_master_key_id         = var.kms_key_arn

  tags = merge(var.tags, {
    Name        = "${local.queue_names[each.key]}-dlq"
    Environment = var.environment
    ManagedBy   = "terraform"
    Project     = "ltidemo"
  })
}

resource "aws_sqs_queue" "this" {
  for_each = var.queues

  name                       = local.queue_names[each.key]
  visibility_timeout_seconds = each.value.visibility_timeout_seconds
  message_retention_seconds  = each.value.message_retention_seconds
  receive_wait_time_seconds  = each.value.long_poll_seconds
  sqs_managed_sse_enabled    = var.kms_key_arn == null
  kms_master_key_id          = var.kms_key_arn

  redrive_policy = jsonencode({
    deadLetterTargetArn = aws_sqs_queue.dlq[each.key].arn
    maxReceiveCount     = each.value.max_receive_count
  })

  tags = merge(var.tags, {
    Name        = local.queue_names[each.key]
    Environment = var.environment
    ManagedBy   = "terraform"
    Project     = "ltidemo"
  })
}

resource "aws_sqs_queue_redrive_allow_policy" "this" {
  for_each = var.queues

  queue_url = aws_sqs_queue.dlq[each.key].url

  redrive_allow_policy = jsonencode({
    redrivePermission = "byQueue"
    sourceQueueArns   = [aws_sqs_queue.this[each.key].arn]
  })
}

