<?php

declare(strict_types=1);

namespace App\Infrastructure\Kafka;

use RuntimeException;

/** Kafka could not be reached, or refused a message. */
final class KafkaException extends RuntimeException {}
