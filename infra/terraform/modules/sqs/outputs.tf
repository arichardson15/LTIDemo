output "queue_arns" {
  value = { for key, queue in aws_sqs_queue.this : key => queue.arn }
}

output "queue_urls" {
  value = { for key, queue in aws_sqs_queue.this : key => queue.url }
}

output "dlq_arns" {
  value = { for key, queue in aws_sqs_queue.dlq : key => queue.arn }
}

