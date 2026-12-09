output "vpc_id" {
  value = aws_vpc.this.id
}

output "vpc_cidr" {
  value = var.vpc_cidr
}

output "public_subnet_ids" {
  value = values(aws_subnet.public)[*].id
}

output "application_subnet_ids" {
  value = values(aws_subnet.application)[*].id
}

output "data_subnet_ids" {
  value = values(aws_subnet.data)[*].id
}

output "availability_zones" {
  value = var.availability_zones
}

output "endpoint_security_group_id" {
  value = try(aws_security_group.endpoints[0].id, null)
}

