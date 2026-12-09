output "ecs_execution_role_arn" {
  value = aws_iam_role.ecs_execution.arn
}

output "ecs_worker_execution_role_arn" {
  value = aws_iam_role.ecs_worker_execution.arn
}

output "application_role_arn" {
  value = aws_iam_role.application.arn
}

output "worker_role_arn" {
  value = aws_iam_role.worker.arn
}

output "lambda_role_arn" {
  value = aws_iam_role.lambda.arn
}

