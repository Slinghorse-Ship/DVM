<?php declare(strict_types=1);

// CLI workers and service entry points use the same module map as HTTP
// requests. Do not initialize unrelated ledgers, PDF or mail code on startup.
require_once __DIR__.'/autoload.php';
// This shared class is outside both manager namespaces.
require_once dirname(__DIR__,2).'/banking/PaymentRules.php';
