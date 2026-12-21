<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Agent\AdminField;
use Pollora\Adi\Domain\Agent\AgentDefinition;
use Pollora\Adi\Domain\Agent\Policy;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;

it('needs only an id and instructions', function (): void {
    $agent = new AgentDefinition('seo-writer', 'Write titles.');

    expect([$agent->label, $agent->abilities])->toBe(['seo-writer', []]);
});

it('keeps the label it is given', function (): void {
    expect((new AgentDefinition('seo-writer', 'Write titles.', label: 'SEO writer'))->label)->toBe('SEO writer');
});

it('may use only the abilities it lists', function (string $ability, bool $allowed): void {
    $agent = new AgentDefinition('seo-writer', 'Write titles.', ['core/read-content']);

    expect($agent->mayUse($ability))->toBe($allowed);
})->with([['core/read-content', true], ['core/read-users', false]]);

it('locks every setting that is not declared editable', function (AdminField $field, bool $editable): void {
    $agent = new AgentDefinition('seo-writer', 'Write titles.', adminEditable: [AdminField::Budget]);

    expect($agent->isAdminEditable($field))->toBe($editable);
})->with([[AdminField::Budget, true], [AdminField::Approval, false]]);

it('refuses a malformed id', function (string $id): void {
    expect(fn (): AgentDefinition => new AgentDefinition($id, 'Write titles.'))
        ->toThrow(InvalidAgentDefinitionException::class);
})->with([[''], ['SEO'], ['seo_writer'], ['-seo'], ['seo-'], ["seo\n"]]);

it('refuses empty instructions', function (): void {
    expect(fn (): AgentDefinition => new AgentDefinition('seo-writer', '  '))
        ->toThrow(InvalidAgentDefinitionException::class, 'no instructions');
});

it('refuses a name that is not an ability', function (string $ability): void {
    expect(fn (): AgentDefinition => new AgentDefinition('seo-writer', 'Write titles.', [$ability]))
        ->toThrow(InvalidAgentDefinitionException::class, 'namespace/slug');
})->with([['read-content'], ['core/'], ['core/Read']]);

it('refuses to guard an ability the agent does not use', function (): void {
    expect(fn (): AgentDefinition => new AgentDefinition(
        'seo-writer',
        'Write titles.',
        ['core/read-content'],
        policy: new Policy(approvalFor: ['core/read-contents']),
    ))->toThrow(InvalidAgentDefinitionException::class, 'core/read-contents');
});

it('equals another declaration of the same agent', function (): void {
    expect(new AgentDefinition('seo-writer', 'Write titles.', ['core/read-content']))
        ->toEqual(new AgentDefinition('seo-writer', 'Write titles.', ['core/read-content']));
});
