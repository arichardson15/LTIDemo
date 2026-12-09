locals {
  name = "ltidemo-${var.environment}"
  tags = merge(var.tags, {
    Environment = var.environment
  })
}

resource "terraform_data" "grading_transport_guard" {
  input = {
    transport = var.grading_transport
    publisher = var.enable_grading_publisher
  }

  lifecycle {
    precondition {
      condition     = !var.enable_grading_publisher || var.grading_transport == "sqs"
      error_message = "The grading outbox publisher can only be enabled with SQS transport."
    }
  }
}

module "networking" {
  source = "../../modules/networking"

  name                       = local.name
  environment                = var.environment
  region                     = var.region
  vpc_cidr                   = "10.40.0.0/16"
  availability_zones         = var.availability_zones
  public_subnet_cidrs        = ["10.40.0.0/20", "10.40.16.0/20"]
  application_subnet_cidrs   = ["10.40.32.0/20", "10.40.48.0/20"]
  data_subnet_cidrs          = ["10.40.64.0/20", "10.40.80.0/20"]
  enable_nat_gateway         = var.enable_nat_gateway
  one_nat_gateway            = true
  enable_interface_endpoints = var.enable_interface_endpoints
  tags                       = local.tags
}

module "security_groups" {
  source = "../../modules/security-groups"

  name                     = local.name
  vpc_id                   = module.networking.vpc_id
  vpc_cidr                 = module.networking.vpc_cidr
  application_subnet_cidrs = ["10.40.32.0/20", "10.40.48.0/20"]
  data_subnet_cidrs        = ["10.40.64.0/20", "10.40.80.0/20"]
  tags                     = local.tags
}

module "ecr" {
  source = "../../modules/ecr"

  name         = local.name
  repositories = ["php", "nginx", "grading-service", "angular"]
  tags         = local.tags
}

module "secrets" {
  source = "../../modules/secrets"

  name = local.name
  secret_names = [
    "app",
    "grading-service",
    "mysql-reader",
    "mysql-writer",
    "reporting-reader",
    "reporting-writer",
    "sqlserver-reader",
    "sqlserver-writer",
  ]
  recovery_window_in_days = 7
  tags                    = local.tags
}

module "queues" {
  source = "../../modules/sqs"

  name        = local.name
  environment = var.environment
  queues = {
    grading = {
      visibility_timeout_seconds = 90
      message_retention_seconds  = 345600
      max_receive_count          = 15
      long_poll_seconds          = 20
    }
    assessment-completed = {
      visibility_timeout_seconds = 60
      message_retention_seconds  = 345600
      max_receive_count          = 5
      long_poll_seconds          = 20
    }
  }
  tags = local.tags
}

module "cloudwatch" {
  source = "../../modules/cloudwatch"

  name = var.environment
  log_groups = {
    api                            = { retention_in_days = 30 }
    nginx                          = { retention_in_days = 30 }
    grading-worker                 = { retention_in_days = 30 }
    reporting-worker               = { retention_in_days = 30 }
    grading-service                = { retention_in_days = 30 }
    "lambda/assessment-completion" = { retention_in_days = 30 }
  }
  tags = local.tags
}

module "mysql" {
  count  = var.enable_data_services ? 1 : 0
  source = "../../modules/rds-mysql"

  identifier              = "${local.name}-mysql"
  subnet_ids              = module.networking.data_subnet_ids
  security_group_ids      = [module.security_groups.mysql_id]
  multi_az                = var.mysql_multi_az
  backup_retention_period = var.database_backup_retention_period
  deletion_protection     = var.database_deletion_protection
  tags                    = local.tags
}

module "sqlserver" {
  count  = var.enable_data_services ? 1 : 0
  source = "../../modules/rds-sqlserver"

  identifier              = "${local.name}-sqlserver"
  engine                  = var.sqlserver_engine
  subnet_ids              = module.networking.data_subnet_ids
  security_group_ids      = [module.security_groups.sqlserver_id]
  backup_retention_period = var.database_backup_retention_period
  deletion_protection     = var.database_deletion_protection
  tags                    = local.tags
}

module "reporting_cache" {
  count  = var.enable_data_services ? 1 : 0
  source = "../../modules/elasticache"

  name                    = "${local.name}-reporting"
  subnet_ids              = module.networking.data_subnet_ids
  security_group_ids      = [module.security_groups.redis_id]
  replicas_per_node_group = var.redis_replicas
  auth_token              = var.redis_auth_token
  tags                    = local.tags
}

module "iam" {
  source = "../../modules/iam"

  name = local.name
  secret_arns = toset([
    module.secrets.secret_arns["app"],
    module.secrets.secret_arns["mysql-reader"],
    module.secrets.secret_arns["grading-service"],
  ])
  worker_secret_arns = toset([
    module.secrets.secret_arns["app"],
    module.secrets.secret_arns["mysql-writer"],
    module.secrets.secret_arns["grading-service"],
  ])
  queue_arns = toset(values(module.queues.queue_arns))
  lambda_queue_arns = var.enable_lambda_function ? toset([
    module.queues.queue_arns["assessment-completed"],
  ]) : toset([])
  log_group_arns = toset(values(module.cloudwatch.log_group_arns))
  tags           = local.tags
}

module "assessment_lambda" {
  count  = var.enable_lambda_function ? 1 : 0
  source = "../lambda"

  name                   = local.name
  function_name          = "${local.name}-assessment-completion"
  role_arn               = module.iam.lambda_role_arn
  source_path            = "${path.root}/../../../../lambda/assessment-completion/handler.mjs"
  event_source_queue_arn = module.queues.queue_arns["assessment-completed"]
  enable_event_source    = var.enable_lambda_event_source
  environment_variables = {
    APP_ENV = var.environment
  }
  tags = local.tags
}

module "alb" {
  source = "../../modules/alb"

  name               = "${local.name}-alb"
  vpc_id             = module.networking.vpc_id
  subnet_ids         = module.networking.public_subnet_ids
  security_group_ids = [module.security_groups.alb_id]
  certificate_arn    = var.certificate_arn
  tags               = local.tags
}

module "ecs" {
  source = "../../modules/ecs"

  name                        = local.name
  cluster_name                = "${local.name}-cluster"
  application_subnet_ids      = module.networking.application_subnet_ids
  security_group_ids          = [module.security_groups.web_id]
  worker_security_group_ids   = [module.security_groups.workers_id]
  execution_role_arn          = module.iam.ecs_execution_role_arn
  worker_execution_role_arn   = module.iam.ecs_worker_execution_role_arn
  task_role_arn               = module.iam.application_role_arn
  log_group_name              = module.cloudwatch.log_group_names["api"]
  nginx_log_group_name        = module.cloudwatch.log_group_names["nginx"]
  worker_log_group_name       = module.cloudwatch.log_group_names["grading-worker"]
  web_image                   = var.web_image
  nginx_image                 = var.nginx_image
  worker_image                = var.worker_image
  web_target_group_arn        = module.alb.target_group_arn
  enable_application_services = var.enable_application_services
  migration_task_enabled      = var.migration_task_enabled
  container_environment = [
    { name = "APP_ENV", value = var.environment },
    { name = "APP_DEBUG", value = "false" },
    { name = "DB_CONNECTION", value = "mysql" },
    { name = "SESSION_DRIVER", value = "database" },
    { name = "CACHE_STORE", value = "database" },
    { name = "QUEUE_CONNECTION", value = "database" },
    { name = "DB_HOST", value = try(module.mysql[0].endpoint, "REPLACE_WITH_MYSQL_ENDPOINT") },
    { name = "DB_DATABASE", value = "ltidemo" },
    { name = "GRADING_PROVIDER", value = "http" },
    { name = "GRADING_SERVICE_URL", value = "http://grading.internal:8080" },
    { name = "REPORTING_DB_HOST", value = try(module.sqlserver[0].endpoint, "REPLACE_WITH_SQLSERVER_ENDPOINT") },
    { name = "REPORTING_DB_DATABASE", value = "ltidemo_reporting" },
    { name = "REPORTING_DB_ENCRYPT", value = "yes" },
    { name = "REPORTING_DB_TRUST_SERVER_CERTIFICATE", value = "false" },
    { name = "GRADING_TRANSPORT", value = var.grading_transport },
    { name = "ASSESSMENT_COMPLETION_EVENTS_ENABLED", value = tostring(var.enable_assessment_completion_events) },
  ]
  container_secrets = [
    { name = "APP_KEY", value_from = module.secrets.secret_arns["app"] },
    { name = "DB_USERNAME", value_from = "${module.secrets.secret_arns["mysql-reader"]}:username::" },
    { name = "DB_PASSWORD", value_from = "${module.secrets.secret_arns["mysql-reader"]}:password::" },
    { name = "GRADING_SERVICE_BEARER_TOKEN", value_from = "${module.secrets.secret_arns["grading-service"]}:token::" },
  ]
  web_container_secrets = [
    { name = "APP_KEY", value_from = module.secrets.secret_arns["app"] },
    { name = "DB_USERNAME", value_from = "${module.secrets.secret_arns["mysql-reader"]}:username::" },
    { name = "DB_PASSWORD", value_from = "${module.secrets.secret_arns["mysql-reader"]}:password::" },
    { name = "GRADING_SERVICE_BEARER_TOKEN", value_from = "${module.secrets.secret_arns["grading-service"]}:token::" },
  ]
  worker_container_secrets = [
    { name = "APP_KEY", value_from = module.secrets.secret_arns["app"] },
    { name = "DB_USERNAME", value_from = "${module.secrets.secret_arns["mysql-writer"]}:username::" },
    { name = "DB_PASSWORD", value_from = "${module.secrets.secret_arns["mysql-writer"]}:password::" },
    { name = "GRADING_SERVICE_BEARER_TOKEN", value_from = "${module.secrets.secret_arns["grading-service"]}:token::" },
  ]
  tags = local.tags
}

