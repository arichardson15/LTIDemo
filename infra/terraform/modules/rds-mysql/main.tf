resource "aws_db_subnet_group" "this" {
  name       = "${var.identifier}-subnets"
  subnet_ids = var.subnet_ids

  tags = merge(var.tags, {
    Name      = "${var.identifier}-subnets"
    ManagedBy = "terraform"
    Project   = "ltidemo"
  })
}

resource "aws_db_instance" "this" {
  identifier                    = var.identifier
  engine                        = "mysql"
  engine_version                = var.engine_version
  instance_class                = var.instance_class
  allocated_storage             = var.allocated_storage
  storage_type                  = "gp3"
  storage_encrypted             = true
  db_name                       = var.database_name
  username                      = var.master_username
  manage_master_user_password   = true
  master_user_secret_kms_key_id = null
  multi_az                      = var.multi_az
  db_subnet_group_name          = aws_db_subnet_group.this.name
  vpc_security_group_ids        = var.security_group_ids
  publicly_accessible           = false
  backup_retention_period       = var.backup_retention_period
  deletion_protection           = var.deletion_protection
  copy_tags_to_snapshot         = true
  skip_final_snapshot           = false
  final_snapshot_identifier     = "${var.identifier}-final"
  apply_immediately             = false

  tags = merge(var.tags, {
    Name      = var.identifier
    ManagedBy = "terraform"
    Project   = "ltidemo"
  })
}

