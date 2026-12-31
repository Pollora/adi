<?php

declare(strict_types=1);

/*
 * The few core classes the WordPress adapters receive or return, loaded without WordPress.
 * Behaviour that depends on a real site (capability mapping, the database) is not doubled here.
 */

if (! class_exists('WP_Error')) {
    final class WP_Error
    {
        public function __construct(private readonly string $code = '', private readonly string $message = '', private readonly mixed $data = null) {}

        public function get_error_code(): string
        {
            return $this->code;
        }

        public function get_error_message(): string
        {
            return $this->message;
        }

        public function get_error_data(): mixed
        {
            return $this->data;
        }
    }
}

if (! class_exists('WP_User')) {
    final class WP_User
    {
        public function __construct(public int $ID = 0) {}
    }
}

if (! class_exists('WP_Ability')) {
    class WP_Ability
    {
        /** @var list<array{int, mixed}> Who ran it, with what. */
        public array $executions = [];

        public Closure $permission;

        public Closure $run;

        /**
         * @param  array<string, mixed>  $schema
         * @param  array<string, mixed>  $meta
         */
        public function __construct(private readonly array $schema = [], private readonly array $meta = [])
        {
            $this->permission = static fn (): bool => true;
            $this->run = static fn (): string => 'done';
        }

        public function get_description(): string
        {
            return 'Does a thing.';
        }

        /**
         * @return array<string, mixed>
         */
        public function get_input_schema(): array
        {
            return $this->schema;
        }

        /**
         * @return array<string, mixed>
         */
        public function get_meta(): array
        {
            return $this->meta;
        }

        public function prepare_input(mixed $input = null): mixed
        {
            return $input;
        }

        public function validate_input(mixed $input = null): mixed
        {
            return true;
        }

        public function check_permissions(mixed $input = null): mixed
        {
            return ($this->permission)($input);
        }

        public function execute(mixed $input = null): mixed
        {
            $this->executions[] = [get_current_user_id(), $input];

            return ($this->run)($input);
        }
    }
}
