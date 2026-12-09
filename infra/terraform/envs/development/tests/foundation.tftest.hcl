mock_provider "aws" {}

run "foundation_plan_does_not_require_aws" {
  command = plan

  variables {
    state_bucket                = "example-state-bucket"
    enable_data_services        = false
    enable_application_services = false
  }

  assert {
    condition     = module.ecs.web_service_enabled == false
    error_message = "Application services must remain disabled without explicit enablement."
  }

  assert {
    condition     = module.ecs.migration_task_prepared == false
    error_message = "Migration task should not be prepared unless explicitly enabled."
  }
}

run "migration_task_is_prepared_without_starting_services" {
  command = plan

  variables {
    state_bucket                = "example-state-bucket"
    enable_data_services        = false
    enable_application_services = false
    migration_task_enabled      = true
    web_image                   = "example/php@sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"
    nginx_image                 = "example/nginx@sha256:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"
  }

  assert {
    condition     = module.ecs.migration_task_prepared == true
    error_message = "Migration task definition must be prepared independently of service activation."
  }

  assert {
    condition     = module.ecs.web_service_enabled == false
    error_message = "Preparing migrations must not start the web service."
  }
}

run "application_services_require_explicit_enablement" {
  command = plan

  variables {
    state_bucket                = "example-state-bucket"
    enable_data_services        = false
    enable_application_services = true
    web_image                   = "example/php@sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"
    nginx_image                 = "example/nginx@sha256:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"
    worker_image                = "example/php@sha256:cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc"
  }

  assert {
    condition     = module.ecs.web_service_enabled == true
    error_message = "Valid immutable images plus explicit enablement must create the web service."
  }
}

run "publisher_requires_sqs_transport" {
  command = plan

  variables {
    state_bucket             = "example-state-bucket"
    enable_data_services     = false
    enable_grading_publisher = true
    grading_transport        = "database"
  }

  expect_failures = [
    terraform_data.grading_transport_guard,
  ]
}

