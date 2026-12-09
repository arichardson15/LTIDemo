data "archive_file" "this" {
  type        = "zip"
  source_file = var.source_path
  output_path = "${path.root}/.terraform/${var.function_name}.zip"
}

resource "aws_lambda_function" "this" {
  function_name                  = var.function_name
  role                           = var.role_arn
  runtime                        = var.runtime
  handler                        = var.handler
  filename                       = data.archive_file.this.output_path
  source_code_hash               = data.archive_file.this.output_base64sha256
  timeout                        = var.timeout_seconds
  memory_size                    = var.memory_size
  reserved_concurrent_executions = var.reserved_concurrency
  publish                        = true

  environment {
    variables = var.environment_variables
  }

  tags = merge(var.tags, {
    Name      = var.function_name
    ManagedBy = "terraform"
    Project   = "ltidemo"
  })
}

resource "aws_lambda_event_source_mapping" "this" {
  count = var.enable_event_source ? 1 : 0

  event_source_arn                   = var.event_source_queue_arn
  function_name                      = aws_lambda_function.this.arn
  enabled                            = true
  batch_size                         = var.batch_size
  maximum_batching_window_in_seconds = var.maximum_batching_window_seconds
  function_response_types            = ["ReportBatchItemFailures"]
  scaling_config {
    maximum_concurrency = var.maximum_concurrency
  }
}

