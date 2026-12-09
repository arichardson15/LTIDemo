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

