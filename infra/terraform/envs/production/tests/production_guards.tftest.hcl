mock_provider "aws" {}

run "rejects_tag_based_web_image" {
  command = plan

  variables {
    state_bucket     = "example-state-bucket"
    web_image        = "example/web:latest"
    nginx_image      = "example/nginx@sha256:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"
    worker_image     = "example/worker@sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"
    certificate_arn  = "arn:aws:acm:us-east-1:123456789012:certificate/00000000-0000-0000-0000-000000000000"
    redis_auth_token = "test-token-that-is-long"
  }

  expect_failures = [
    var.web_image,
  ]
}

run "enforces_production_security_contract" {
  command = plan

  variables {
    state_bucket     = "example-state-bucket"
    web_image        = "example/php@sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"
    nginx_image      = "example/nginx@sha256:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"
    worker_image     = "example/worker@sha256:cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc"
    certificate_arn  = "arn:aws:acm:us-east-1:123456789012:certificate/00000000-0000-0000-0000-000000000000"
    redis_auth_token = "test-token-that-is-long"
  }

  assert {
    condition     = module.environment.production_security_contract.private_ecs_workloads
    error_message = "Production ECS workloads must remain private."
  }

  assert {
    condition     = module.environment.production_security_contract.https_ingress
    error_message = "Production must require an ACM certificate for HTTPS ingress."
  }

  assert {
    condition     = module.environment.production_security_contract.mysql_deletion_protection
    error_message = "Production MySQL deletion protection must be enabled."
  }

  assert {
    condition     = module.environment.production_security_contract.redis_authentication
    error_message = "Production Redis authentication must be configured."
  }

  assert {
    condition     = module.environment.production_security_contract.immutable_images
    error_message = "Every production application image must be an immutable digest."
  }
}

