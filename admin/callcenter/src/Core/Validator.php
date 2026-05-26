<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Fluent input validator.
 * Usage:
 *   $v = Validator::make($request->all(), ['email' => 'required|email', 'age' => 'required|int|min:18']);
 *   if ($v->fails()) Response::error('Validation failed', 422, $v->errors());
 */
final class Validator
{
    private array $errors = [];

    private function __construct(private readonly array $data, private readonly array $rules) {}

    public static function make(array $data, array $rules): self
    {
        $v = new self($data, $rules);
        $v->run();
        return $v;
    }

    public function fails(): bool { return !empty($this->errors); }
    public function errors(): array { return $this->errors; }

    private function run(): void
    {
        foreach ($this->rules as $field => $ruleStr) {
            $value = $this->data[$field] ?? null;
            $rules = explode('|', $ruleStr);

            foreach ($rules as $rule) {
                [$name, $arg] = str_contains($rule, ':')
                    ? explode(':', $rule, 2)
                    : [$rule, null];

                $error = $this->check($field, $value, $name, $arg);
                if ($error !== null) {
                    $this->errors[$field] = $error;
                    break; // first error per field
                }
            }
        }
    }

    private function check(string $field, mixed $value, string $rule, ?string $arg): ?string
    {
        return match ($rule) {
            'required' => (empty($value) && $value !== '0' && $value !== 0)
                ? "$field is required"
                : null,

            'string' => (!is_string($value) && $value !== null)
                ? "$field must be a string"
                : null,

            'int' => (filter_var($value, FILTER_VALIDATE_INT) === false && $value !== null)
                ? "$field must be an integer"
                : null,

            'email' => ($value !== null && !filter_var($value, FILTER_VALIDATE_EMAIL))
                ? "$field must be a valid email"
                : null,

            'mobile' => ($value !== null && !preg_match('/^\+?[0-9]{7,15}$/', (string) $value))
                ? "$field must be a valid mobile number"
                : null,

            'min' => ($value !== null && strlen((string) $value) < (int) $arg)
                ? "$field must be at least $arg characters"
                : null,

            'max' => ($value !== null && strlen((string) $value) > (int) $arg)
                ? "$field must not exceed $arg characters"
                : null,

            'min_val' => ($value !== null && (float) $value < (float) $arg)
                ? "$field must be at least $arg"
                : null,

            'in' => ($value !== null && !in_array($value, explode(',', $arg ?? ''), true))
                ? "$field must be one of: $arg"
                : null,

            'nullable' => null, // always passes; allows empty

            default => null,
        };
    }
}
