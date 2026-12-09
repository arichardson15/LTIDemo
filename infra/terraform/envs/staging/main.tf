module "environment" {
  source = "../../modules/environment"

  region                              = var.region
  environment                         = "staging"
  state_bucket                        = var.state_bucket
  enable_nat_gateway                  = true
  enable_interface_endpoints          = true
  enable_data_services                = true
  enable_application_services         = var.enable_application_services
  web_image                           = var.web_image
  nginx_image                         = var.nginx_image
  worker_image                        = var.worker_image
  grading_transport                   = var.grading_transport
  enable_assessment_completion_events = var.enable_assessment_completion_events
  enable_lambda_function              = var.enable_lambda_function
  enable_lambda_event_source          = var.enable_lambda_event_source
  migration_task_enabled              = var.migration_task_enabled
  certificate_arn                     = var.certificate_arn
  redis_auth_token                    = var.redis_auth_token
  tags                                = var.tags
}

