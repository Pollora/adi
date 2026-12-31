<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ModelInsights;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Agent\ModelTier;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Infrastructure\WordPress\Capabilities;
use Pollora\Adi\Infrastructure\WordPress\RestInsights;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunFacts;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunJournal;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;

beforeEach(function (): void {
    global $wpdb, $wp_rest_server;

    (new RunSchema($wpdb))->install();
    (new Capabilities)->install();

    foreach (['adi_runs', 'adi_run_events'] as $table) {
        $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', $wpdb->prefix.$table));
    }

    $this->previous = get_current_user_id();
    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder('alt-writer'))->instructions('Write.')->profile(ModelTier::Standard));

    $wp_rest_server = null;
    (new RestInsights(
        $agents,
        static fn (): ModelInsights => new ModelInsights(new WpdbRunFacts($wpdb)),
        static fn (): array => ['small' => ['fake/small'], 'standard' => ['fake/mid']],
    ))->register();
    rest_get_server();

    // One run of twenty decisions: nineteen as asked, one edited first.
    $this->decided = function (bool $dryRun = false) use ($wpdb): void {
        $trigger = Trigger::manual();
        $run = Run::queue(wp_generate_uuid4(), 'alt-writer', $trigger, IdempotencyKey::for('alt-writer', $trigger, occurrence: wp_generate_uuid4()), new DateTimeImmutable, dryRun: $dryRun);
        (new WpdbRunStore($wpdb))->add($run);
        $journal = new WpdbRunJournal($wpdb);
        $record = static fn (RunEventType $type, array $details, int $second = 0) => $journal->record(new RunEvent($run->id, $type, new DateTimeImmutable('2030-01-01 00:00:00 +'.$second.' seconds'), $details));
        $record(RunEventType::StatusChanged, ['status' => 'running']);
        $record(RunEventType::ModelCalled, ['provider' => 'fake', 'model' => 'mid', 'error' => 'Overloaded.']);
        $record(RunEventType::ModelCalled, ['provider' => 'fake', 'model' => 'mid']);

        foreach (range(1, 20) as $number) {
            $record(RunEventType::ApprovalRequested, ['approval' => "a{$number}"]);
            $record(RunEventType::ApprovalDecided, ['approval' => "a{$number}", 'approved' => true] + ($number === 1 ? ['edited' => true] : []));
        }

        $record(RunEventType::StatusChanged, ['status' => 'completed'], 7);
    };

    $this->as = function (string ...$capabilities): void {
        $user = wp_insert_user(['user_login' => 'insight-'.bin2hex(random_bytes(8)), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);

        foreach ($capabilities as $capability) {
            get_userdata($user)->add_cap($capability);
        }

        wp_set_current_user($user);
    };
});

afterEach(function (): void {
    global $wp_rest_server;

    remove_all_actions('rest_api_init');
    add_action('rest_api_init', 'register_initial_settings', 10);
    add_action('rest_api_init', 'create_initial_rest_routes', 99);
    $wp_rest_server = null;
    wp_set_current_user($this->previous);
});

it('counts by model what the journal says, and suggests without changing anything', function (): void {
    ($this->decided)();
    // A dry run is not the work of the site.
    ($this->decided)(true);
    ($this->as)(Capability::View->value);

    $data = rest_do_request(new WP_REST_Request('GET', '/adi/v1/insights'))->get_data();

    expect($data['agents'][0]['models'])->toBe([[
        'model' => 'fake/mid', 'runs' => 1, 'calls' => 2, 'failed_calls' => 1, 'decisions' => 20, 'approved' => 19,
        'average_cost_micros' => 0, 'average_seconds' => 7,
    ]])->and($data['suggestions'])->toHaveCount(1)
        ->and($data['suggestions'][0])->toMatchArray(['type' => 'try_smaller_tier', 'agent' => 'alt-writer', 'tier' => 'standard', 'to' => 'small', 'count' => 20, 'of' => 19])
        ->and(rest_do_request(new WP_REST_Request('POST', '/adi/v1/insights'))->get_status())->toBe(404);
});

it('shows the figures to who may look only', function (): void {
    wp_set_current_user(0);

    expect(rest_do_request(new WP_REST_Request('GET', '/adi/v1/insights'))->get_status())->toBe(401);
});
