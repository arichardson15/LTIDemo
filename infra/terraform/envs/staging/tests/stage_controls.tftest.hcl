mock_provider "aws" {}

run "lambda_event_source_is_off_by_default" {
  command = plan

  variables {
    state_bucket = "example-state-bucket"
  }

  assert {
    condition     = module.environment.lambda_event_source_enabled == false
    error_message = "Lambda event-source activation must remain disabled by default."
  }
}

run "lambda_event_source_is_independently_enableable" {
  command = plan

  variables {
    state_bucket               = "example-state-bucket"
    enable_lambda_function     = true
    enable_lambda_event_source = true
  }

  assert {
    condition     = module.environment.lambda_event_source_enabled == true
    error_message = "Lambda event-source activation must be independently controllable."
  }
}
