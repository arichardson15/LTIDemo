output "cluster_arn" {
  value = aws_ecs_cluster.this.arn
}

output "web_task_definition_arn" {
  value = try(aws_ecs_task_definition.web[0].arn, null)
}

output "worker_task_definition_arn" {
  value = try(aws_ecs_task_definition.worker[0].arn, null)
}

output "migration_task_definition_arn" {
  value = try(aws_ecs_task_definition.migration[0].arn, null)
}

output "web_service_enabled" {
  value = var.enable_application_services && var.web_image != null && var.nginx_image != null
}

output "migration_task_prepared" {
  value = var.migration_task_enabled && var.web_image != null
}

