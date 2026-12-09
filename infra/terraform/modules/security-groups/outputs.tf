output "alb_id" {
  value = aws_security_group.alb.id
}

output "web_id" {
  value = aws_security_group.web.id
}

output "workers_id" {
  value = aws_security_group.workers.id
}

output "grading_service_id" {
  value = aws_security_group.grading_service.id
}

output "mysql_id" {
  value = aws_security_group.mysql.id
}

output "sqlserver_id" {
  value = aws_security_group.sqlserver.id
}

output "redis_id" {
  value = aws_security_group.redis.id
}

