<?php

namespace Tests\Unit;

use App\Services\DatabaseConnectionFailure;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class DatabaseConnectionFailureTest extends TestCase
{
    public function test_connection_errors_are_identified_and_redacted(): void
    {
        $error = new PDOException('Sensitive connection details');
        $error->errorInfo = ['HY000', 1040, 'Sensitive connection details'];

        $this->assertSame(1040, DatabaseConnectionFailure::code($error));
        $this->assertSame('Database connection unavailable. Code: 1040',
            DatabaseConnectionFailure::safeMessage(new RuntimeException('Wrapper', 0, $error)));
    }

    public function test_other_database_errors_are_not_classified_as_connection_failures(): void
    {
        $error = new PDOException('Sensitive query details');
        $error->errorInfo = ['23000', 1062, 'Sensitive query details'];

        $this->assertNull(DatabaseConnectionFailure::code($error));
        $this->assertSame('Database operation failed.', DatabaseConnectionFailure::safeMessage($error));
    }
}
