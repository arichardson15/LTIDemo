output "function_arn" {
  value = aws_lambda_function.this.arn
}

output "function_name" {
  value = aws_lambda_function.this.function_name
}

output "event_source_mapping_uuid" {
  value = try(aws_lambda_event_source_mapping.this[0].uuid, null)
}

