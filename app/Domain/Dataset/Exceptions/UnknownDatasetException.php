<?php

namespace App\Domain\Dataset\Exceptions;

use RuntimeException;

/**
 * Thrown when the gateway is asked to read a DatasetKind that has no registered reader
 * (Dataset Explorer context).
 */
final class UnknownDatasetException extends RuntimeException {}
