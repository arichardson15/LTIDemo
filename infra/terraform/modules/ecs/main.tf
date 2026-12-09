locals {
  services_enabled = var.enable_application_services
  common_tags = merge(var.tags, {
    ManagedBy = "terraform"
    Project   = "ltidemo"
  })
}

resource "aws_ecs_cluster" "this" {
  name = var.cluster_name

  setting {
    name  = "containerInsights"
    value = "enabled"
  }

  tags = merge(local.common_tags, {
    Name = var.cluster_name
  })
}

resource "aws_ecs_task_definition" "web" {
  count = var.web_image == null || var.nginx_image == null ? 0 : 1

  family                   = "${var.name}-web"
  requires_compatibilities = ["FARGATE"]
  network_mode             = "awsvpc"
  cpu                      = var.cpu
  memory                   = var.memory
  execution_role_arn       = var.execution_role_arn
  task_role_arn            = var.task_role_arn

  container_definitions = jsonencode([
    {
      name        = "php"
      image       = var.web_image
      essential   = true
      environment = var.container_environment
      secrets     = coalesce(var.web_container_secrets, var.container_secrets)
      healthCheck = {
        command     = ["CMD-SHELL", "php-fpm -t"]
        interval    = 30
        timeout     = 5
        retries     = 3
        startPeriod = 20
      }
      logConfiguration = {
        logDriver = "awslogs"
        options = {
          awslogs-group         = var.log_group_name
          awslogs-region        = data.aws_region.current.name
          awslogs-stream-prefix = "web-php"
          mode                  = "non-blocking"
          max-buffer-size       = "4m"
        }
      }
    },
    {
      name        = "nginx"
      image       = var.nginx_image
      essential   = true
      stopTimeout = 15
      portMappings = [
        {
          containerPort = 80
          hostPort      = 80
          protocol      = "tcp"
        }
      ]
      dependsOn = [
        {
          containerName = "php"
          condition     = "HEALTHY"
        }
      ]
      healthCheck = {
        command     = ["CMD-SHELL", "wget -qO- http://127.0.0.1/up >/dev/null || exit 1"]
        interval    = 15
        timeout     = 3
        retries     = 3
        startPeriod = 20
      }
      logConfiguration = {
        logDriver = "awslogs"
        options = {
          awslogs-group         = coalesce(var.nginx_log_group_name, var.log_group_name)
          awslogs-region        = data.aws_region.current.name
          awslogs-stream-prefix = "web-nginx"
          mode                  = "non-blocking"
          max-buffer-size       = "4m"
        }
      }
    }
  ])

  tags = merge(local.common_tags, { Name = "${var.name}-web" })
}

resource "aws_ecs_service" "web" {
  count = local.services_enabled && var.web_image != null && var.nginx_image != null ? 1 : 0

  name            = "${var.name}-web"
  cluster         = aws_ecs_cluster.this.id
  task_definition = aws_ecs_task_definition.web[0].arn
  desired_count   = var.web_desired_count
  launch_type     = "FARGATE"

  deployment_circuit_breaker {
    enable   = true
    rollback = true
  }

  deployment_minimum_healthy_percent = 100
  deployment_maximum_percent         = 200

  network_configuration {
    subnets          = var.application_subnet_ids
    security_groups  = var.security_group_ids
    assign_public_ip = false
  }

  load_balancer {
    target_group_arn = var.web_target_group_arn
    container_name   = "nginx"
    container_port   = 80
  }

  tags = local.common_tags
}

resource "aws_ecs_task_definition" "worker" {
  count = var.worker_image == null ? 0 : 1

  family                   = "${var.name}-worker"
  requires_compatibilities = ["FARGATE"]
  network_mode             = "awsvpc"
  cpu                      = var.cpu
  memory                   = var.memory
  execution_role_arn       = coalesce(var.worker_execution_role_arn, var.execution_role_arn)
  task_role_arn            = var.task_role_arn

  container_definitions = jsonencode([
    {
      name      = "grading-worker"
      image     = var.worker_image
      essential = true
      command = var.grading_transport == "sqs" ? [
        "php", "artisan", "queue:work", "grading_sqs", "--queue=grading",
        "--sleep=2", "--tries=0", "--timeout=45", "--max-time=3600", "--no-interaction"
        ] : [
        "php", "artisan", "queue:work", "database", "--queue=grading",
        "--sleep=2", "--tries=0", "--timeout=45", "--max-time=3600", "--no-interaction"
      ]
      environment = concat(var.container_environment, [
        { name = "GRADING_TRANSPORT", value = var.grading_transport },
      ])
      secrets     = coalesce(var.worker_container_secrets, var.container_secrets)
      stopTimeout = 60
      logConfiguration = {
        logDriver = "awslogs"
        options = {
          awslogs-group         = coalesce(var.worker_log_group_name, var.log_group_name)
          awslogs-region        = data.aws_region.current.name
          awslogs-stream-prefix = "grading-worker"
          mode                  = "non-blocking"
          max-buffer-size       = "4m"
        }
      }
    }
  ])

  tags = merge(local.common_tags, { Name = "${var.name}-worker" })
}

resource "aws_ecs_service" "worker" {
  count = local.services_enabled && var.worker_image != null ? 1 : 0

  name            = "${var.name}-worker"
  cluster         = aws_ecs_cluster.this.id
  task_definition = aws_ecs_task_definition.worker[0].arn
  desired_count   = var.worker_desired_count
  launch_type     = "FARGATE"

  deployment_circuit_breaker {
    enable   = true
    rollback = true
  }

  network_configuration {
    subnets          = var.application_subnet_ids
    security_groups  = var.worker_security_group_ids
    assign_public_ip = false
  }

  tags = local.common_tags
}

resource "aws_ecs_task_definition" "migration" {
  count = var.migration_task_enabled && var.web_image != null ? 1 : 0

  family                   = "${var.name}-migration"
  requires_compatibilities = ["FARGATE"]
  network_mode             = "awsvpc"
  cpu                      = var.cpu
  memory                   = var.memory
  execution_role_arn       = coalesce(var.worker_execution_role_arn, var.execution_role_arn)
  task_role_arn            = var.task_role_arn

  container_definitions = jsonencode([
    {
      name        = "migration"
      image       = var.web_image
      essential   = true
      command     = ["php", "artisan", "migrate", "--force"]
      environment = var.container_environment
      secrets     = var.container_secrets
      logConfiguration = {
        logDriver = "awslogs"
        options = {
          awslogs-group         = var.log_group_name
          awslogs-region        = data.aws_region.current.name
          awslogs-stream-prefix = "migration"
          mode                  = "non-blocking"
          max-buffer-size       = "4m"
        }
      }
    }
  ])

  tags = merge(local.common_tags, { Name = "${var.name}-migration" })
}

data "aws_region" "current" {}

