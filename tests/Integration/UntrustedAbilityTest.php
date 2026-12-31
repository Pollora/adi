<?php

declare(strict_types=1);

use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Infrastructure\WordPress\AbilityToolGateway;

beforeEach(function (): void {
    $this->names = [];

    foreach (['says' => true, 'silent' => null, 'vague' => 'maybe', 'trusted' => false] as $kind => $untrusted) {
        $name = 'it/'.$kind.'-'.bin2hex(random_bytes(6));
        WP_Abilities_Registry::get_instance()->register($name, [
            'label' => $kind,
            'description' => 'Read.',
            'category' => 'site',
            'input_schema' => ['type' => 'object', 'properties' => []],
            'permission_callback' => '__return_true',
            'execute_callback' => '__return_empty_array',
            'meta' => ['annotations' => ['readonly' => true]] + ($untrusted === null ? [] : ['untrusted' => $untrusted]),
        ]);
        $this->names[$kind] = $name;
    }
});

afterEach(function (): void {
    foreach ($this->names as $name) {
        WP_Abilities_Registry::get_instance()->unregister($name);
    }
});

it('reads from a registered ability whether third parties write what it returns', function (): void {
    $described = (new AbilityToolGateway(new AgentRegistry))->describe(array_values($this->names));

    expect(array_column(array_map(static fn ($tool): array => ['name' => $tool->ability, 'untrusted' => $tool->untrusted], $described), 'untrusted', 'name'))
        ->toBe(array_combine(array_values($this->names), [true, false, true, false]));
});
