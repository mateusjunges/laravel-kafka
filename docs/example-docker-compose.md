---
title: Example docker-compose file
weight: 7
---

To try this package locally, you need a Kafka broker running on your machine. The quickest way is [Docker](https://docs.docker.com/). This `docker-compose.yml` file runs a single Kafka broker in KRaft mode, so it does not need ZooKeeper:

```yml
services:
  kafka:
    image: apache/kafka:4.4.0
    container_name: kafka
    ports:
      - "9092:9092"
    environment:
      KAFKA_NODE_ID: 1
      KAFKA_PROCESS_ROLES: broker,controller
      KAFKA_CONTROLLER_QUORUM_VOTERS: 1@kafka:9093
      KAFKA_LISTENERS: HOST://:9092,DOCKER://:29092,CONTROLLER://:9093
      KAFKA_ADVERTISED_LISTENERS: HOST://localhost:9092,DOCKER://kafka:29092
      KAFKA_LISTENER_SECURITY_PROTOCOL_MAP: HOST:PLAINTEXT,DOCKER:PLAINTEXT,CONTROLLER:PLAINTEXT
      KAFKA_INTER_BROKER_LISTENER_NAME: DOCKER
      KAFKA_CONTROLLER_LISTENER_NAMES: CONTROLLER
      KAFKA_OFFSETS_TOPIC_REPLICATION_FACTOR: 1
      KAFKA_TRANSACTION_STATE_LOG_REPLICATION_FACTOR: 1
      KAFKA_TRANSACTION_STATE_LOG_MIN_ISR: 1
      KAFKA_GROUP_INITIAL_REBALANCE_DELAY_MS: 0
      KAFKA_AUTO_CREATE_TOPICS_ENABLE: "true"
```

Start it with `docker compose up -d`. Topics are created the first time a message is published to them.

The broker listens on two addresses:

- `localhost:9092`, for applications running on your machine. Set `KAFKA_BROKERS=localhost:9092`.
- `kafka:29092`, for applications running in another container of the same Compose project, such as Laravel Sail. Set `KAFKA_BROKERS=kafka:29092`.

To manage topics, use the Kafka scripts shipped in the image:

```bash
docker exec kafka /opt/kafka/bin/kafka-topics.sh --bootstrap-server kafka:29092 --create --topic orders --partitions 3
docker exec kafka /opt/kafka/bin/kafka-console-consumer.sh --bootstrap-server kafka:29092 --topic orders --from-beginning
```
