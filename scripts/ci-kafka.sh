#!/usr/bin/env bash
#
# Start a one-node Kafka for a CI job on a port the system picks, and tell
# the later steps where it is (tracker G-165).
#
# A service container on a fixed port (9092:9092) clashes with anything else
# on the runner that holds it. A port Docker picks at random does not work for
# Kafka on its own: the broker tells clients which address to use next, and it
# would name its own port, not the one published on the runner. So the port is
# chosen first and the broker is told to listen on, and announce, exactly that.
#
#   scripts/ci-kafka.sh      writes KAFKA_TEST_BROKERS to $GITHUB_ENV
set -euo pipefail

image="apache/kafka:3.9.1"
name="ci-kafka"

port="$(python3 -c 'import socket; s = socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1])')"

# The controller port stays inside the container; only the client port is
# published, on the runner's loopback address.
docker run -d --name "$name" -p "127.0.0.1:$port:$port" \
    -e KAFKA_NODE_ID=1 \
    -e KAFKA_PROCESS_ROLES=broker,controller \
    -e KAFKA_LISTENERS="PLAINTEXT://:$port,CONTROLLER://:9093" \
    -e KAFKA_ADVERTISED_LISTENERS="PLAINTEXT://127.0.0.1:$port" \
    -e KAFKA_CONTROLLER_LISTENER_NAMES=CONTROLLER \
    -e KAFKA_LISTENER_SECURITY_PROTOCOL_MAP=CONTROLLER:PLAINTEXT,PLAINTEXT:PLAINTEXT \
    -e KAFKA_CONTROLLER_QUORUM_VOTERS=1@localhost:9093 \
    -e KAFKA_OFFSETS_TOPIC_REPLICATION_FACTOR=1 \
    -e KAFKA_TRANSACTION_STATE_LOG_REPLICATION_FACTOR=1 \
    -e KAFKA_TRANSACTION_STATE_LOG_MIN_ISR=1 \
    -e KAFKA_GROUP_INITIAL_REBALANCE_DELAY_MS=0 \
    -e KAFKA_NUM_PARTITIONS=1 \
    "$image" > /dev/null

for _ in $(seq 1 60); do
    if docker exec "$name" /opt/kafka/bin/kafka-broker-api-versions.sh --bootstrap-server "127.0.0.1:$port" > /dev/null 2>&1; then
        echo "Kafka is ready on 127.0.0.1:$port"
        echo "KAFKA_TEST_BROKERS=127.0.0.1:$port" >> "${GITHUB_ENV:-/dev/stdout}"
        exit 0
    fi
    sleep 2
done

echo "Kafka did not become ready within two minutes." >&2
docker logs --tail 50 "$name" >&2 || true
exit 1
