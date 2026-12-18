<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Billing;

use PHPUnit\Framework\TestCase;

final class StaticGuardTest extends TestCase
{
    private const FORBIDDEN_FUNCTIONS = ['round', 'floor', 'ceil', 'number_format', 'floatval', 'doubleval', 'fdiv', 'fmod', 'pow', 'sqrt', 'intval', 'settype'];

    private const FLOAT_BOUNDARY = 'JsonNumber.php';

    public function test_no_floating_point_arithmetic_in_the_engine(): void
    {
        foreach ($this->files() as $file) {
            $boundary = basename($file) === self::FLOAT_BOUNDARY;
            $tokens = token_get_all((string) file_get_contents($file));
            foreach ($tokens as $i => $token) {
                $name = basename($file);
                if ($token === '/') {
                    $this->fail("Division operator in {$name}");
                }
                if (! is_array($token)) {
                    continue;
                }
                [$id, $text] = $token;
                $this->assertNotSame(T_DNUMBER, $id, "Float literal in {$name}");
                $this->assertNotSame(T_POW, $id, "Power operator in {$name}");
                $this->assertNotSame(T_DIV_EQUAL, $id, "Division in {$name}");
                if ($id === T_DOUBLE_CAST) {
                    $this->assertTrue($boundary, "Float cast in {$name}");
                }
                if ($id === T_STRING) {
                    $lower = strtolower($text);
                    $this->assertNotContains($lower, self::FORBIDDEN_FUNCTIONS, "{$lower} in {$name}");
                    $this->assertDoesNotMatchRegularExpression('/\A(bc|gmp_)/', $lower, "{$lower} in {$name}");
                    if ($lower === 'float') {
                        $this->assertTrue($boundary, "float type in {$name}");
                    }
                    if ($lower === 'sprintf') {
                        $this->assertTrue($boundary, "sprintf in {$name}");
                    }
                }
            }
        }
    }

    public function test_the_engine_is_independent_of_the_framework_and_the_context(): void
    {
        $forbidden = ['Illuminate\\', 'Livewire\\', 'App\\Models', 'App\\Http', 'App\\Policies', 'Carbon', 'DB::', 'config(', 'app(', 'auth(', 'now(', 'request(', 'session(', 'Facades', 'env(', 'date(', 'time(', 'rand('];
        foreach ($this->files() as $file) {
            $source = (string) file_get_contents($file);
            foreach ($forbidden as $needle) {
                $this->assertStringNotContainsString($needle, $source, basename($file)." uses {$needle}");
            }
            $this->assertStringContainsString('declare(strict_types=1);', $source, basename($file));
        }
    }

    public function test_size_limits_for_new_code(): void
    {
        foreach ($this->files() as $file) {
            $this->assertLessThanOrEqual(250, count(file($file)), basename($file));
            $class = 'App\\Services\\Billing\\Economics\\'.basename($file, '.php');
            foreach ((new \ReflectionClass($class))->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                $length = $method->getEndLine() - $method->getStartLine() + 1;
                $this->assertLessThanOrEqual(30, $length, "{$class}::{$method->getName()}");
            }
        }
    }

    private function files(): array
    {
        $files = glob(__DIR__.'/../../../../app/Services/Billing/Economics/*.php');
        $this->assertNotEmpty($files);

        return $files;
    }
}
