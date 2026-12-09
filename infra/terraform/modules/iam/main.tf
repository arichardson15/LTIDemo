locals {
  ecs_tasks_assume_policy = jsonencode({
    Version = "2012-10-17"
    Statement = [{
      Effect = "Allow"
      Principal = {
        Service = "ecs-tasks.amazonaws.com"
      }
      Action = "sts:AssumeRole"
    }]
  })

  lambda_assume_policy = jsonencode({
    Version = "2012-10-17"
    Statement = [{
      Effect = "Allow"
      Principal = {
        Service = "lambda.amazonaws.com"
      }
      Action = "sts:AssumeRole"
    }]
  })
}

resource "aws_iam_role" "ecs_execution" {
  name               = "${var.name}-ecs-execution"
  assume_role_policy = local.ecs_tasks_assume_policy

  tags = merge(var.tags, {
    Name      = "${var.name}-ecs-execution"
    ManagedBy = "terraform"
    Project   = "ltidemo"
  })
}

resource "aws_iam_role_policy_attachment" "ecs_execution" {
  role       = aws_iam_role.ecs_execution.name
  policy_arn = "arn:aws:iam::aws:policy/service-role/AmazonECSTaskExecutionRolePolicy"
}

data "aws_iam_policy_document" "ecs_execution_secrets" {
  statement {
    effect    = "Allow"
    actions   = ["secretsmanager:GetSecretValue"]
    resources = tolist(var.secret_arns)
  }
}

resource "aws_iam_role_policy" "ecs_execution_secrets" {
  count  = length(var.secret_arns) == 0 ? 0 : 1
  name   = "${var.name}-ecs-execution-secrets"
  role   = aws_iam_role.ecs_execution.id
  policy = data.aws_iam_policy_document.ecs_execution_secrets.json
}

resource "aws_iam_role" "ecs_worker_execution" {
  name               = "${var.name}-ecs-worker-execution"
  assume_role_policy = local.ecs_tasks_assume_policy

  tags = merge(var.tags, {
    Name      = "${var.name}-ecs-worker-execution"
    ManagedBy = "terraform"
    Project   = "ltidemo"
  })
}

resource "aws_iam_role_policy_attachment" "ecs_worker_execution" {
  role       = aws_iam_role.ecs_worker_execution.name
  policy_arn = "arn:aws:iam::aws:policy/service-role/AmazonECSTaskExecutionRolePolicy"
}

data "aws_iam_policy_document" "ecs_worker_execution_secrets" {
  statement {
    effect    = "Allow"
    actions   = ["secretsmanager:GetSecretValue"]
    resources = tolist(var.worker_secret_arns)
  }
}

resource "aws_iam_role_policy" "ecs_worker_execution_secrets" {
  count  = length(var.worker_secret_arns) == 0 ? 0 : 1
  name   = "${var.name}-ecs-worker-execution-secrets"
  role   = aws_iam_role.ecs_worker_execution.id
  policy = data.aws_iam_policy_document.ecs_worker_execution_secrets.json
}
resource "aws_iam_role" "application" {
  name               = "${var.name}-application"
  assume_role_policy = local.ecs_tasks_assume_policy

  tags = merge(var.tags, {
    Name      = "${var.name}-application"
    ManagedBy = "terraform"
    Project   = "ltidemo"
  })
}

data "aws_iam_policy_document" "application" {
  dynamic "statement" {
    for_each = length(var.queue_arns) == 0 ? [] : [1]

    content {
      effect = "Allow"
      actions = [
        "sqs:SendMessage",
        "sqs:GetQueueAttributes",
        "sqs:GetQueueUrl",
      ]
      resources = tolist(var.queue_arns)
    }
  }

  dynamic "statement" {
    for_each = var.grading_service_arn == null ? [] : [1]

    content {
      effect    = "Allow"
      actions   = ["servicediscovery:DiscoverInstances"]
      resources = [var.grading_service_arn]
    }
  }
}

resource "aws_iam_role_policy" "application" {
  role   = aws_iam_role.application.id
  policy = data.aws_iam_policy_document.application.json
}

resource "aws_iam_role" "worker" {
  name               = "${var.name}-worker"
  assume_role_policy = local.ecs_tasks_assume_policy

  tags = merge(var.tags, {
    Name      = "${var.name}-worker"
    ManagedBy = "terraform"
    Project   = "ltidemo"
  })
}

data "aws_iam_policy_document" "worker" {
  dynamic "statement" {
    for_each = length(var.queue_arns) == 0 ? [] : [1]

    content {
      effect = "Allow"
      actions = [
        "sqs:ReceiveMessage",
        "sqs:DeleteMessage",
        "sqs:ChangeMessageVisibility",
        "sqs:GetQueueAttributes",
        "sqs:GetQueueUrl",
      ]
      resources = tolist(var.queue_arns)
    }
  }
}

resource "aws_iam_role_policy" "worker" {
  count  = length(var.queue_arns) == 0 ? 0 : 1
  role   = aws_iam_role.worker.id
  policy = data.aws_iam_policy_document.worker.json
}

resource "aws_iam_role" "lambda" {
  name               = "${var.name}-lambda"
  assume_role_policy = local.lambda_assume_policy

  tags = merge(var.tags, {
    Name      = "${var.name}-lambda"
    ManagedBy = "terraform"
    Project   = "ltidemo"
  })
}

resource "aws_iam_role_policy_attachment" "lambda_logs" {
  role       = aws_iam_role.lambda.name
  policy_arn = "arn:aws:iam::aws:policy/service-role/AWSLambdaBasicExecutionRole"
}

data "aws_iam_policy_document" "lambda_queue" {
  dynamic "statement" {
    for_each = length(var.lambda_queue_arns) == 0 ? [] : [1]

    content {
      effect = "Allow"
      actions = [
        "sqs:ReceiveMessage",
        "sqs:DeleteMessage",
        "sqs:GetQueueAttributes",
        "sqs:ChangeMessageVisibility",
      ]
      resources = tolist(var.lambda_queue_arns)
    }
  }
}

resource "aws_iam_role_policy" "lambda_queue" {
  count  = length(var.lambda_queue_arns) == 0 ? 0 : 1
  name   = "${var.name}-lambda-queue"
  role   = aws_iam_role.lambda.id
  policy = data.aws_iam_policy_document.lambda_queue.json
}

