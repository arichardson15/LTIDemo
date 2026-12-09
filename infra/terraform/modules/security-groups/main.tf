locals {
  tags = merge(var.tags, {
    ManagedBy = "terraform"
    Project   = "ltidemo"
  })
}

resource "aws_security_group" "alb" {
  name        = "${var.name}-alb"
  description = "Public HTTPS ingress to the LTIDemo ALB."
  vpc_id      = var.vpc_id

  ingress {
    description = "HTTPS"
    protocol    = "tcp"
    from_port   = 443
    to_port     = 443
    cidr_blocks = ["0.0.0.0/0"]
  }

  ingress {
    description = "HTTP redirect"
    protocol    = "tcp"
    from_port   = 80
    to_port     = 80
    cidr_blocks = ["0.0.0.0/0"]
  }

  egress {
    protocol    = "-1"
    from_port   = 0
    to_port     = 0
    cidr_blocks = ["0.0.0.0/0"]
  }

  tags = merge(local.tags, { Name = "${var.name}-alb" })
}

resource "aws_security_group" "web" {
  name        = "${var.name}-web"
  description = "ALB-to-Nginx and same-task Nginx-to-PHP traffic."
  vpc_id      = var.vpc_id

  ingress {
    description     = "HTTP from ALB"
    protocol        = "tcp"
    from_port       = 80
    to_port         = 80
    security_groups = [aws_security_group.alb.id]
  }

  egress {
    protocol    = "-1"
    from_port   = 0
    to_port     = 0
    cidr_blocks = ["0.0.0.0/0"]
  }

  tags = merge(local.tags, { Name = "${var.name}-web" })
}

resource "aws_security_group" "grading_service" {
  name        = "${var.name}-grading-service"
  description = "Private grading-service ingress from application workloads."
  vpc_id      = var.vpc_id

  ingress {
    description     = "Grading service from application subnets"
    protocol        = "tcp"
    from_port       = 8080
    to_port         = 8080
    security_groups = [aws_security_group.web.id, aws_security_group.workers.id]
  }

  egress {
    protocol    = "-1"
    from_port   = 0
    to_port     = 0
    cidr_blocks = ["0.0.0.0/0"]
  }

  tags = merge(local.tags, { Name = "${var.name}-grading-service" })
}

resource "aws_security_group" "workers" {
  name        = "${var.name}-workers"
  description = "Private ECS worker egress and internal dependencies."
  vpc_id      = var.vpc_id

  egress {
    protocol    = "-1"
    from_port   = 0
    to_port     = 0
    cidr_blocks = ["0.0.0.0/0"]
  }

  tags = merge(local.tags, { Name = "${var.name}-workers" })
}

resource "aws_security_group" "mysql" {
  name        = "${var.name}-mysql"
  description = "MySQL ingress from application workloads only."
  vpc_id      = var.vpc_id

  ingress {
    description     = "MySQL from web and workers"
    protocol        = "tcp"
    from_port       = 3306
    to_port         = 3306
    security_groups = [aws_security_group.web.id, aws_security_group.workers.id]
  }

  tags = merge(local.tags, { Name = "${var.name}-mysql" })
}

resource "aws_security_group" "sqlserver" {
  name        = "${var.name}-sqlserver"
  description = "SQL Server ingress from reporting workloads only."
  vpc_id      = var.vpc_id

  ingress {
    description     = "SQL Server from workers"
    protocol        = "tcp"
    from_port       = 1433
    to_port         = 1433
    security_groups = [aws_security_group.workers.id]
  }

  tags = merge(local.tags, { Name = "${var.name}-sqlserver" })
}

resource "aws_security_group" "redis" {
  name        = "${var.name}-redis"
  description = "Redis ingress from reporting workloads only."
  vpc_id      = var.vpc_id

  ingress {
    description     = "Redis from reporting workers"
    protocol        = "tcp"
    from_port       = 6379
    to_port         = 6379
    security_groups = [aws_security_group.workers.id]
  }

  tags = merge(local.tags, { Name = "${var.name}-redis" })
}

