<?php

namespace App\Services\Arkan;

use RuntimeException;

/** Canonical Arkan warehouse missing/invalid: B2B must fail closed, never 500/arbitrary. */
final class CanonicalWarehouseConfigurationException extends RuntimeException {}
