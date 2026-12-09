output "vpc_id" {
  value = module.networking.vpc_id
}

output "ecr_repository_urls" {
  value = module.ecr.repository_urls
}

output "secret_arns" {
  value = module.secrets.secret_arns
}

output "queue_urls" {
  value = module.queues.queue_urls
}

output "ecs_cluster_arn" {
  value = module.ecs.cluster_arn
}

output "application_services_enabled" {
  value = module.ecs.web_service_enabled
}

output "migration_task_prepared" {
  value = module.ecs.migration_task_prepared
}

output "lambda_event_source_enabled" {
  value = var.enable_lambda_function && var.enable_lambda_event_source
}

output "production_security_contract" {
  value = {
    private_ecs_workloads         = true
    https_ingress                 = var.certificate_arn != null
    mysql_encrypted               = true
    mysql_backup_retention_days   = var.database_backup_retention_period
    mysql_deletion_protection     = var.database_deletion_protection
    sqlserver_encrypted           = true
    sqlserver_deletion_protection = var.database_deletion_protection
    redis_transit_encryption      = true
    redis_authentication          = var.redis_auth_token != null
    immutable_images              = var.web_image != null && var.nginx_image != null && var.worker_image != null
  }
}

