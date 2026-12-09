#!/bin/bash
set -euo pipefail

# Illustrative ECS-on-EC2 bootstrap only. It does not contain credentials and
# must be rendered into an approved launch template before use.

readonly ECS_CLUSTER_NAME="${ECS_CLUSTER_NAME:?Set through launch-template user data}"
readonly AWS_REGION="${AWS_REGION:?Set through launch-template user data}"

cat >/etc/ecs/ecs.config <<EOF
ECS_CLUSTER=${ECS_CLUSTER_NAME}
ECS_AWSVPC_BLOCK_IMDS=true
ECS_ENABLE_CONTAINER_METADATA=true
ECS_CONTAINER_INSTANCE_TAGS={"service":"ltidemo","managed":"ecs"}
ECS_LOGLEVEL=info
AWS_DEFAULT_REGION=${AWS_REGION}
EOF

systemctl enable --now ecs
