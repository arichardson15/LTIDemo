resource "aws_service_discovery_private_dns_namespace" "this" {
  name        = "${var.name}.internal"
  description = "Private service discovery namespace for LTIDemo workloads."
  vpc         = var.vpc_id

  tags = merge(var.tags, {
    Name      = "${var.name}.internal"
    ManagedBy = "terraform"
    Project   = "ltidemo"
  })
}

resource "aws_service_discovery_service" "grading" {
  name = var.service_name

  dns_config {
    namespace_id = aws_service_discovery_private_dns_namespace.this.id

    dns_records {
      ttl  = 10
      type = "A"
    }

    routing_policy = "MULTIVALUE"
  }

  health_check_custom_config {
    failure_threshold = 1
  }

  tags = merge(var.tags, {
    Name      = var.service_name
    ManagedBy = "terraform"
    Project   = "ltidemo"
  })
}

