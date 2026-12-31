<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Evaluation\EvaluationReport;
use Pollora\Adi\Domain\Evaluation\Expectation;
use Pollora\Adi\EvaluationRegistry;
use Pollora\Adi\Infrastructure\WordPress\Capabilities;
use Pollora\Adi\Infrastructure\WordPress\RestEvaluations;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;
use Pollora\Adi\Infrastructure\WordPress\WpdbEvaluationStore;

beforeEach(function (): void {
    global $wpdb, $wp_rest_server;

    (new RunSchema($wpdb))->install();
    (new Capabilities)->install();
    $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', $wpdb->prefix.'adi_evaluations'));
    $this->previous = get_current_user_id();
    $wp_rest_server = null;
});

afterEach(function (): void {
    global $wp_rest_server;

    remove_all_actions('rest_api_init');
    add_action('rest_api_init', 'register_initial_settings', 10);
    add_action('rest_api_init', 'create_initial_rest_routes', 99);
    $wp_rest_server = null;
    wp_set_current_user($this->previous);
});

it('keeps the last report of each model and shows it to who may look', function (): void {
    global $wpdb;

    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder('alt-writer'))->label('Alt texts')->instructions('Write.'));
    $datasets = new EvaluationRegistry;
    $datasets->dataset('alt-writer')->case('a photo', [], [Expectation::json()]);
    $store = new WpdbEvaluationStore($wpdb);

    foreach ([0.5, 0.75] as $score) {
        $store->save(new EvaluationReport('alt-writer', 'default', 'fake/a', 4, 4, 2, $score, 120, 3, new DateTimeImmutable));
    }

    (new RestEvaluations($agents, $datasets, static fn (): WpdbEvaluationStore => $store))->register();
    rest_get_server();
    $user = wp_insert_user(['user_login' => 'eval-'.bin2hex(random_bytes(8)), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
    get_userdata($user)->add_cap(Capability::View->value);
    wp_set_current_user($user);

    $data = rest_do_request(new WP_REST_Request('GET', '/adi/v1/evaluations'))->get_data();

    expect($data['datasets'])->toBe([['agent' => 'alt-writer', 'label' => 'Alt texts', 'dataset' => 'default', 'cases' => 1]])
        ->and($data['reports'])->toHaveCount(1)
        ->and($data['reports'][0])->toMatchArray(['model' => 'fake/a', 'score' => 0.75, 'cost_micros' => 120]);
});
