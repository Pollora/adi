# adi

<p>
  <a href="LICENSE"><img src="https://img.shields.io/github/license/Pollora/adi" alt="License"></a>
</p>

Autonomous AI agents for WordPress and Pollora. Agents are declared in code, run in the background under a dedicated user, stay within a budget, and leave a trace of every action. The ones that write ask a human first when they should.

> **Status: in development.** Nothing is released yet. Agents can be declared, started by your code, an action, a schedule or the command line, approved and tested. The work is planned in five lots; follow them through the [milestones](https://github.com/Pollora/adi/milestones) and the epic issues.

> Part of [Pollora](https://pollora.dev), the Laravel framework for WordPress. The name comes from the ADI, the *Autonomous Drone Insects* of *Black Mirror* — bees, like everything in Pollora. Ours are designed not to be hijacked.

## What it will do

```php
#[Agent('seo-writer', label: 'SEO writer')]
#[Uses('core/read-content', 'pollora/update-post-meta')]
#[Profile(tier: ModelTier::Standard)]
#[Budget(perRun: 0.10, perMonth: 15.00, onExceed: OnExceed::Downgrade)]
#[RequiresApproval]
#[OnAction('transition_post_status', when: 'publish')]
final class SeoWriter extends BaseAgent
{
    public function instructions(): string
    {
        return view('agents.seo-writer')->render();
    }
}
```

- **Agents in code**, with PHP attributes or a fluent API, versioned and tested like the rest of the project. Agents can also be created in the admin with [AdiTrainer](https://github.com/Pollora/adi-trainer), within the limits the developer sets.
- **Abilities as tools.** Agents act only through WordPress abilities they are allowed to use, under a dedicated user per agent.
- **Budgets** per site, agent, mission and step, reserved before every model call.
- **Model routing** from the task's profile: the code never names a model.
- **Missions** that chain several agents, built on the [Neuron AI](https://github.com/neuron-core/neuron-ai) workflow engine, with human checkpoints.
- **Dry-run and undo**: see the diff of what an agent would change, apply it, roll it back.
- **Security modes against prompt injection**, chosen per agent.
- **AI Act**: technical provenance, proof of human review, public notice when article 50 requires it.
- **Tests and evaluations**: fake models for unit tests, an anti-injection suite, evaluation datasets.

## Declaring agents

An agent is a class with attributes, or a call to the fluent API. Both give the same definition.

```php
Adi::agent('seo-writer')
    ->uses('core/read-content', 'pollora/update-post-meta')
    ->profile(ModelTier::Standard)
    ->budget(perMonth: (float) get_option('seo_budget', 15))
    ->requiresApproval()
    ->instructions(fn () => view('agents.seo-writer')->render());
```

A class completes its attributes with what is only known at run time in `configure(AgentBuilder $agent)`. Lists add up, and an argument left out keeps what the attribute said.

Classes are found by [pollora/discovery](https://github.com/Pollora/discovery). Add `AgentDiscovery` to the engine:

```php
$engine->addDiscovery('agents', new AgentDiscovery(Adi::agents()));
```

Two agents with the same id, or an ability that is not registered, are errors that name the culprit. Destructive abilities always wait for a human, whatever the declaration says.

## Running abilities

`AbilityToolGateway` runs a tool as the user of the agent: one per agent, named `adi-{agent}`, with the `adi_agent` role, created on its first use. The role reads only: grant each agent what it needs on its own account, for instance `wp user add-cap adi-writer edit_posts`. Call `(new AgentAccount)->register()` when your code boots, to close sign-in, password reset, application passwords and the rights on agents to those users.

A call goes through when the agent declares the ability and the ability accepts the agent user. A run someone asked for is also checked against that person, and while the ability runs the agent user has no capability they lack. This bounds what an ability checks with capabilities: one that reads or writes without checking any gives the same to the agent as to anyone allowed to call it.
## Budgets

`WpdbBudgetLedger` sets an amount aside before a call to a model, and books what it cost afterwards. It draws from the run, the agent for the month and, when you give one, the site for the month; an amount is taken from all of them or from none. An agent with no `#[Budget]` has no cap of its own.

```php
global $wpdb;

(new LedgerSchema($wpdb))->install(); // when your code boots: an update does not fire activation

$ledger = new WpdbBudgetLedger($wpdb, siteMonthly: Money::of(100));
$prices = new ConfiguredPricingSource(['anthropic/some-model' => ['input' => 3, 'output' => 15]]);
$reservation = $ledger->reserve($run, $budget, (new CostEstimator($prices))->estimate($request));
```

`#[Budget]`'s `onExceed` says what happens when a cap is reached:

| `OnExceed` | What the run does |
|---|---|
| `Stop` (default) | It ends, over budget |
| `Downgrade` | It carries on with a model of a lower tier the data may still go to, and ends when none fits |
| `Alert` | It goes past the caps of the agent and of the run, and the monthly cap warns; those of the site and of outside assistants still stop it. With no monthly cap, that of the run stops it |
| `Ask` | Not available yet: it stops |

Prices are per million tokens, in the currency of the budgets. A model with no price is refused. A reservation nobody settles is given back after an hour. Do not call the ledger inside a database transaction of yours: MySQL would commit it.

The integration suite needs a WordPress on MySQL: `WP_PATH=/path/to/wordpress composer test:integration`.

### Budgets set from the admin

`EffectiveBudgets` gives the cap of the site, the alert threshold (80% by default) and the price of each model: what the code sets comes first and cannot be changed from the admin; for the rest, what was saved with `ChangeBudgets` applies. Give `EffectiveBudgets` to whatever takes a `PricingSource`, and its `siteCap()` to the ledger. Saved settings that cannot be read spend nothing.

```php
$budgets = new EffectiveBudgets(new WpdbBudgetSettingsStore($wpdb), $codePrices, $codeSiteCap);
$ledger = new WpdbBudgetLedger($wpdb, $budgets->siteCap());

(new RestBudgets(
    $agents,
    fn () => $budgets,
    fn () => $ledger,
    fn () => new ChangeBudgets($budgets, new WpdbBudgetSettingsStore($wpdb)),
    fn () => $router->models(),
))->register(); // GET and POST adi/v1/budgets, for adi_manage_budgets
```

The first debit of a month that takes the site, an agent or the work of outside assistants to the alert threshold of its cap (80 % unless set otherwise) fires `adi/budget/alert`, once, after the debit is committed:

```php
add_action('adi/budget/alert', function (string $scope, ?string $agentId, Money $spent, Money $cap): void {
    // $scope is `site`, `agent` or `delegated`.
}, 10, 4);
```

### Calls per minute

`WpdbCallRate` caps how often models are called, 30 times a minute for an agent and 60 for the site unless told otherwise. Install its table with `RateSchema` when your code boots, and give it to `ExecuteRun` as `rate`: a run waits for the next minute, and ends when that would take it past its time limit.

## Storing runs

`WpdbRunStore`, `WpdbRunJournal`, `WpdbConversationStore` and `WpdbApprovalStore` keep the state of each run, what happened during it, what was said and what was approved, in four tables that `RunSchema` creates. The database arbitrates between processes: one idempotency key holds one run, a run is changed only by a writer who read its latest version, and a place in a conversation is written once. What they hold is erased after a while (see below).

```php
global $wpdb;

(new RunSchema($wpdb))->install(); // when your code boots: an update does not fire activation
```

### Figures and suggestions

`GET /adi/v1/insights` (`adi_view`) gives, for each agent and model over 90 days: runs, calls and failed calls, approvals decided and approved as asked, average cost and time at work. Dry runs are left out, and only the 2,000 newest runs of the site are read. From 20 cases it suggests a smaller or larger tier, or names a model that often fails. It only reads: nothing changes what an agent uses.

```php
(new RestInsights(Adi::agents(), fn () => new ModelInsights(new WpdbRunFacts($wpdb)), $settings->tiers(...)))->register();
```

## Evaluations

Declare reference cases, then compare models on them:

```php
Adi::evaluation('alt-writer')
    ->case('a photo', ['attachment' => 12], [
        Expectation::length(20, 125),
        Expectation::contains('garden'),
        Expectation::proposes('core/update-media'),
        Expectation::that('does not start with "image of"', fn (Outcome $o) => ! str_starts_with(strtolower($o->answer), 'image of')),
        Expectation::judged('Describes what a blind reader needs, without guessing names.'),
    ]);
```

```bash
wp adi eval alt-writer --models=anthropic/claude-haiku-4-5,anthropic/claude-sonnet-4-6 --max-cost=1 --min-score=80 --user=editor
```

`Expectation::proposes()` sees the abilities that can be simulated: any other never proposes. Each case is a dry run: it reads the site, writes nothing, and its proposals are discarded once checked. Calls are real: they count in the budgets, and `--max-cost` stops further cases. A judged expectation is scored by the expert tier, under the sensitivity of the agent. Text checks use Neuron's assertions; its runner and judge are not used, as they would call a provider outside the budgets and the kill switch. Reports keep figures only, and `GET /adi/v1/evaluations` (`adi_view`) returns the last one of each model. Human judgement is the approval rate of `/adi/v1/insights`.

```php
(new EvalCommand(Adi::agents(), Adi::evaluations(), $evaluation, $router))->register();
(new RestEvaluations(Adi::agents(), Adi::evaluations(), fn () => new WpdbEvaluationStore($wpdb)))->register();
```

`$evaluation` builds `EvaluateAgent` with a `StartRun` given `new NoDispatch`, and an `ExecuteRun` whose router is `ConfiguredModelRouter::only($model, $providers)` for a named model, so that the sensitivity of the agent still excludes providers.

## Usage report

`GET /adi/v1/usage?from=2030-01&to=2030-03` (`adi_view`, an application password works) gives, by month, what each agent did inside each mission or outside any: runs, completed, failed or timed out, finished, approvals decided and approved as proposed, cost, and time saved. `format=csv` returns the same rows as a file. Up to 12 months at once; this month when none is named.

Months are those of the site, and a run belongs to the month it was started in. Dry runs and evaluations are billed but are not work done: their cost is kept apart and they count nowhere else. Costs come from the journal, billed failed calls included.

Time saved is your estimate of what one job takes a person, times the jobs completed:

```php
Adi::agent('alt-writer')->timeSaved(5); // or #[EstimatedTimeSaved(minutes: 5)]
```

```php
(new RestUsage(Adi::agents(), Adi::missions(), fn () => new WpdbUsageReader($wpdb)))->register();
```

## Outside assistants

adi offers five abilities, so that an assistant connected to the site (through MCP Connector, for instance) can hand work to agents as the person it is connected as:

| Ability | Does | Right |
|---|---|---|
| `adi/list-agents` | The agents and missions that can be given work | `adi_run_tasks` |
| `adi/run-agent` | Gives a task, returns the run id | `adi_run_tasks` |
| `adi/start-mission` | Starts a mission | `adi_run_tasks` |
| `adi/get-run` | Where a run or mission run stands, what it answered and proposes | their own, or `adi_view` |
| `adi/cancel-run` | Stops a run or mission run | their own, or `adi_approve` |

Nothing approves here: what waits for a person is decided in the admin. An agent user is refused, and no agent can be given an `adi/*` ability. What a run handled is sent only to whoever asked for it or may approve, and never where content is redacted.

Runs started this way are `delegated`: on top of the other caps they draw from an envelope of their own, capped by `delegated_monthly_micros` on `/budgets` (no cap of its own until set). Each ability names the OAuth scope it needs in `meta.oauth_scope` (`adi:run`) and its sentence for the consent screen in `meta.oauth_scope_description`, for the server that exposes it to enforce.

```php
(new AdiAbilities(Adi::agents(), Adi::missions(), $runs, $missionRuns, $conversations, $changesets,
    fn () => $startRun, fn () => $startMission, fn () => $cancelRun, fn () => $decideMission))->register(); // before init
new WpdbBudgetLedger($wpdb, $siteMonthly, delegatedMonthly: $budgets->delegatedCap());
```

## Watching runs

`ObservedRunJournal` stores each fact, then tells observers. With `HookObserver`, each one is a WordPress action, `pollora/adi/<type>`, that receives the `RunEvent`: `status_changed`, `model_called`, `tool_started`, `tool_called`, `approval_requested`, `approval_decided` and `changeset_applied`.

```php
$journal = new ObservedRunJournal(new WpdbRunJournal($wpdb), new HookObserver); // give it to every use case that records

add_action('pollora/adi/approval_requested', function (RunEvent $event): void {
    // $event->runId, $event->at, $event->details
});
```

A listener runs inside the worker that carries the run, so it should be quick. One that fails is logged and the run goes on. A run that was just queued is not announced yet.

### What is kept, and for how long

Inputs, the conversation, what each call was given and answered, the reason a run ended and the comment of a decision are erased 30 days after the run ended. Changesets, the arguments and values they hold included, are kept 90 days (`new Retention(changesetDays: 90)`), then lose their content; what a dry run proposes has its own duration (see [Dry runs](#dry-runs)). The runs, their facts, their cost and tokens, and who decided what stay. A run that waits for a person loses nothing.

```php
$retention = new Retention(days: 30, redacted: false);
$journal = new RedactedRunJournal(new ObservedRunJournal(new WpdbRunJournal($wpdb), new HookObserver), $retention);
$purgeRuns = new PurgeRuns(new WpdbRunContent($wpdb), $retention); // RunScheduler runs it every five minutes
```

With `redacted: true`, for a site that handles personal data, neither the journal nor the hooks are given any content, and what a run needed to go on (inputs, conversation, arguments waiting for approval) is erased at the first purge after it ended. It is still sent to the model: which provider may receive personal data is what the router decides.

Erasing is not undone, and backups of the database keep what they held. A run is still never started twice: the key that tells so stays.

## Calling a model

`AiClientModelGateway` sends a request through the AI Client of WordPress. It asks exactly the model the request names, never a substitute, declares the abilities as tools without letting the client run them, and says whether a failed call is worth trying again. The client reports no cached tokens, so a cost computed from it can exceed what the provider bills when its cache is used.

## Running an agent

`StartRun` admits the work a trigger asks for and hands it to a `Dispatcher`; `ExecuteRun` then carries it, in the background, through the model and its tools. Nothing starts by itself unless you register the triggers (see below).

```php
$run = (new StartRun($agents, $runs, $dispatcher, $killSwitch))->start('seo-writer', Trigger::manual(), ['post' => 42]);

(new ExecuteRun($agents, $runs, $journal, $conversations, $router, $gateway, $tools, $ledger, $prices, $killSwitch, $approvals))->execute($run->id);
```

`RunScheduler` listens for the runs `WordPressDispatcher` sends, to Action Scheduler when it is there and to WP-Cron otherwise:

```php
(new RunScheduler(fn () => $executeRun, fn () => $sweepRuns, fn () => $purgeRuns))->register(); // when your code boots
```

Every five minutes `SweepRuns` sends again the runs still queued, and fails those silent for longer than they may last, naming the calls whose outcome is unknown. A run that lost its process is not started again. Both rest on WP-Cron: on a quiet site, or with `DISABLE_WP_CRON`, call `wp-cron.php` from a system cron. A run holds its worker for as long as it lasts, so the other tasks of the same queue wait behind it. An agent runs three runs at once at most (`limits(maxConcurrentRuns: …)`): the others stay queued, and the sweep sends them again five minutes later or more, the longest unsent first. With a backlog, a run may wait through several sweeps after a place is free.

The kill switch stops one agent or all of them, with `$killSwitch = new WpdbKillSwitch($wpdb)`:

```php
$stop = new StopAgents($agents, $runs, $journal, $killSwitch);
$stop->stop('seo-writer'); // or $stop->stop() for every agent
$stop->resume('seo-writer');
```

A stopped agent refuses new runs, the runs waiting for a worker or an approval are cancelled, and a running one stops before its next model call or tool call. The two levels are independent: `resume()` does not restart an agent stopped by name. Cancelled runs are not restarted, and they keep their idempotency key: to ask for the same work again, pass a new `occurrence`.

`ConfiguredModelRouter` gives each tier its models, and sends personal data only to the providers listed for it. A run stops at its limit of steps, time or context, or when its budget has no room. When one call of an answer needs approval, none of them runs and the run waits (see below). A dry run executes only the abilities that read. An agent with `#[Output(SeoReport::class)]` completes only when its answer is JSON with exactly the public properties of that class: strings, numbers, booleans, backed enums, objects, and arrays whose items are named by `#[ListOf(...)]`. adi checks the answer itself, whatever the provider does with the schema; no real provider has been tried yet. Agents declaring another security mode are refused. The `vision` and `minContextTokens` of a profile are not taken into account yet, and every `OnExceed` mode stops like `Stop`.

### Links

What a model writes, in its answer and in the arguments of its calls, loses the external links it was not given: a link carries data out as soon as something follows it. A link stays when it goes to an allowed domain, or when the run read that whole address, character for character, in its instructions, its inputs or a tool result: a part of it was not given. Addresses are read as a browser reads them (HTML attributes, Markdown destinations, style sheets, tabs and line breaks, missing slashes, the escapes of a JSON answer). Anything else becomes `#link-removed`, and a text that writes a link so as to hide where it goes is removed whole.

`ExecuteRun` takes the allowed domains as a `LinkPolicy`; none by default. `EffectiveSettings::linkDomains()` gives those saved from the admin, which the composer of `ExecuteRun` adds to the domain of the site.

### Content written by others

An ability that returns what third parties wrote (comments, orders, form entries, pages of other sites) says so in its `meta`: `'untrusted' => true`. Its results reach the model named as data, and once a run has read such content, every write it asks for waits for a person, whatever the approval policy of the agent. A dry run writes nothing and is not held up. In a mission, the steps that come after one that read such content are held the same way.

## Triggers

Declare what starts an agent, with attributes or with `on(Trigger::…)`, then register once when your code boots:

```php
#[Agent('seo-writer')]
#[OnAction('transition_post_status', when: 'publish')]
#[OnSchedule('daily')]
#[OnCommand]
final class SeoWriter extends BaseAgent { /* … */ }

$start = fn () => new StartRun($agents, $runs, new WordPressDispatcher, $killSwitch);

(new Triggers($agents, $start))->register();    // actions and schedules
(new RunCommand($agents, $start))->register();  // wp adi run
```

A trigger only queues a run: no model is called in the request. Agents are bound at the end of `init`, so an action that fires earlier is not heard. An agent that is stopped or broken is skipped, and the request goes on.

**Actions.** The run is told the name of the hook and, for each argument, only a number, a boolean or the type and id of a WordPress object. A string is kept only when it names a post status, a post type or a taxonomy of the site, or is the value of `when`: nothing tells a password or a key from another string. The agent reads what it needs through an ability, which checks its rights. `when` compares with the first argument: `publish` on `transition_post_status` also matches every later update of a published post. One run is started per request for the same hook and the same captured arguments: two calls that differ only in what is left out count as one. With the block editor and classic meta boxes, one save sends a second request, which can start a second run. Revisions, autosaves and auto-drafts are ignored, and so is whatever happens while an agent works, so that an agent does not start itself. What an agent leaves to be done later, such as a post it scheduled, can still start it: the monthly budget is the limit there. Actions that hand over a credential, such as `password_reset`, are refused.

A run started by an action or a schedule acts with the rights of the agent alone, whoever caused it. **Bound to a public action, such as a new comment, an agent can be started by any visitor**: give it a monthly budget, and only the abilities that this can safely reach.

**Schedules** use WP-Cron, with its recurrences. The first run comes one interval after the schedule is planned. An agent that no longer asks for one has its event removed when it next fires; `$triggers->unschedule()` removes them all.

**Command.** `wp adi run seo-writer --input='{"post":42}'` queues a run of an agent that declares `#[OnCommand]`. With `--user`, the run is also bounded by the rights of that user.

## Approving what an agent asks

A call that destroys, one whose effect is not declared, a write that cannot be undone (see below), a call that publishes, and, with `requiresApproval()`, any write, wait for a person. `$approvals->pending(20)` lists them with the ability and the exact arguments it would be given.

```php
(new Capabilities)->install(); // when your code boots: without it, nobody may approve

$approvals = new WpdbApprovalStore($wpdb);
$settle = new SettleRun($runs, $journal, $approvals, $dispatcher);
$decide = new DecideApproval($runs, $journal, $approvals, new AgentAccount, $settle);

$decide->approve($approvalId, get_current_user_id(), 'Checked.');
$decide->refuse($approvalId, get_current_user_id(), 'Keep that page.');
```

Pass the id of the user who is asking, never one they sent. `DecideApproval` refuses a user that does not exist, runs an agent or lacks `adi_approve`. With `new DecideApproval(…, fourEyes: true)`, whoever asked for a run cannot approve its calls, but can still refuse them. This only covers runs someone asked for: one started by an action, a schedule or `wp adi run` without `--user` has no such person, so whoever published the post that started it can approve it. On a site with a single person, four eyes leaves such a run waiting until it is refused.

The first decision on a call stands. One refusal cancels the run, and none of the calls it waited for is made. Once all are approved, the run is sent back to a worker, which makes exactly those calls: the rights of the agent and of who started the run, the kill switch and the budget are read again. If the agent came to require more approvals in the meantime, the run waits again. Who decided, when and with what comment is kept, and an approval names its author as editorial owner of the change. Requests do not expire.

`SweepRuns` takes the same `SettleRun`, to send again an approved run that was lost or found its agent full: one approved in the very instant it stopped may wait for that sweep, up to ten minutes.

## Changesets

A write is recorded when the class of its ability can tell what it would change: a subclass of `WP_Ability`, registered with `ability_class`, that has these three methods.

```php
public function preview(mixed $input): array|WP_Error; // writes nothing
// [['type' => 'post', 'id' => '42', 'before' => [...], 'after' => [...], 'reversible' => true], ...]
// Only the fields the call touches. `id` is null for a creation, `after` for a removal.

public function state(string $type, string $id, array $fields): ?array; // the same fields, as they are now

public function createdId(mixed $result): ?string; // what a creation made
public function restore(string $type, string $id, ?array $before): true|WP_Error; // needed to undo
```

`AbilityToolGateway` calls `preview()` as the agent, after checking the same rights as for the call itself, writes the change down, runs the ability, then keeps the state it reads back, after a failure too. When the change cannot be written down, the ability is not run. A change left `applying` is one whose outcome nobody knows. Keep out of `before` what changes on every save, such as the date of modification.

**A write ability without these methods cannot be undone, and always waits for a person**, whatever the policy. So does one without `restore`, or whose `restorable()` says no: its changes are written down as final. So does a destructive one. Its changeset only says that it was called, and with what. A call that `preview()` marks `reversible: false` is refused when its ability declares that it merely writes: declare it destructive. `WpdbChangesetStore` reads the changes of a run; undoing them is not there yet.

A write to a post is refused when saving it would also strip HTML from a field the call leaves alone: that happens when the agent user, or whoever asked for the run, may not save unfiltered HTML, and the post holds an embed or a script someone who may wrote.

## Dry runs

A dry run reads as usual and writes nothing: each write is kept as a pending change, with what the object holds and what it would hold, and nobody is asked to approve. An agent declared with `#[DryRun]` or `dryRun()` only ever simulates; any other can be asked to, per task:

```php
$start()->start('seo-writer', Trigger::manual(), ['post' => 42], dryRun: true);
```

```bash
wp adi run seo-writer --dry-run
```

A call is refused, and nothing is kept, when it could not be undone, or when it touches what an earlier call of the same run already proposes to change, a change of status included: each one is read against the site as it is. Two calls can still depend on each other in ways only the second write shows; applying then stops there, and says so. A creation gives no id, so nothing later in the run can use what it would have made.

A pending change can be applied for 7 days (`new Retention(pendingDays: 7)`), then it is erased. It is kept that long on a redacted site too.

### Applying what was proposed

```php
use Pollora\Adi\Application\ApplyChangeset;

$changesets = new WpdbChangesetStore($wpdb);
$apply = new ApplyChangeset($agents, $runs, $journal, $changesets, new AbilityToolGateway($agents, changesets: $changesets), new AgentAccount, $killSwitch, $retention);

$application = $apply->apply($runId, get_current_user_id()); // applied, calls, error
```

Applying is approving: it needs a person with `adi_approve`, publications included, and takes `fourEyes: true` as `DecideApproval` does. The run must have completed. The calls are made again through their abilities, with the rights of the agent and of who started the run, never by writing the values read earlier.

Every call is checked before the first one is made: each must still change the same objects, from the same values to the same values. One that would not, because someone edited the object since, refuses the whole changeset and nothing is written. Only the fields a call touches are compared. Some of them follow others: WordPress moves the date of a draft each time it is saved, so publishing a draft edited since the simulation is refused.

A call that fails while applying stops the ones after it. What was already written stays, and the result says how many calls were made. Each pending change is made once, whatever the number of requests.

### Undoing a run

```php
use Pollora\Adi\Application\UndoRun;
use Pollora\Adi\Infrastructure\WordPress\WpChangeReversal;

$undo = new UndoRun($runs, $journal, $changesets, new WpChangeReversal, new AgentAccount);

$reversal = $undo->undo($runId, get_current_user_id()); // restored, unrestored, conflicts
```

It needs a person with `adi_approve` and a run that is over. Changes are put back newest first, through their abilities, as the user of the agent. The HTML filters are off while it writes, so what goes back is what the site held. The kill switch and the removal of an agent do not stop an undo.

Nothing is written over someone else's work. Each object is read first: when a field the run touched no longer holds what the run left there, the whole undo is refused and `conflicts` lists every such change. Only those fields are compared.

What cannot be put back is listed in `unrestored`, with the reason, and the rest is restored: a permanent deletion, a write whose ability could not tell what it changed, an object removed since, values erased by the retention, or a restore the ability refuses, such as removing a menu someone added items to. A post the run created goes to the bin.

An undo that stops part way, on a refusal or a dead process, is asked again and carries on. Undoing also discards what the run proposed and nobody applied. Applying and undoing a run never happen at the same time. WordPress hooks fire on restore as on any write, so what they did the first time, such as sending a message, is not taken back.

## Rights

`(new Capabilities)->install()`, when your code boots, gives each role its rights once. A right you then take back from a role stays taken back; `uninstall()` removes them all.

| Capability | Allows | Given to |
| --- | --- | --- |
| `adi_view` | Read the dashboard and the journal | Administrator, editor |
| `adi_run_tasks` | Give a task to an existing agent | Administrator, editor |
| `adi_approve` | Approve or refuse what an agent asks | Administrator, editor |
| `adi_manage_agents` | Create and change agents and missions | Administrator |
| `adi_manage_budgets` | Set budgets and prices | Administrator |
| `adi_kill_switch` | Stop agents and let them work again | Administrator |

Only `adi_approve` is enforced by adi today. `StartRun` and `StopAgents` have no user to check, triggers included: code that lets someone call them checks `(new AgentAccount)->may($userId, Capability::RunTasks)` first. An approved call acts with the rights of the agent and of who asked for the run, not of who approved it: an editor can approve what their own role would not let them do. An agent user holds none of these rights, whatever role it is given, once `AgentAccount` is registered.

## REST API

`adi/v1` is what AdiTrainer and integrations use. Register both halves when your code boots:

```php
$fourEyes = false; // give the same answer to both use cases below

(new RestApi($agents, $runs, $journal, $approvals, $changesets, redacted: $retention->redacted, budgets: $ledger, killSwitch: $killSwitch, fourEyes: $fourEyes, conversations: $conversations, preview: $gateway))->register();

(new RestActions(
    $agents,
    $runs,
    $approvals,
    start: fn () => new StartRun($agents, $runs, new WordPressDispatcher, $killSwitch),
    decide: fn () => new DecideApproval($runs, $journal, $approvals, new AgentAccount, $settle, fourEyes: $fourEyes),
    apply: fn () => new ApplyChangeset($agents, $runs, $journal, $changesets, $gateway, new AgentAccount, $killSwitch, $retention, fourEyes: $fourEyes),
    undo: fn () => new UndoRun($runs, $journal, $changesets, new WpChangeReversal, new AgentAccount),
    cancel: fn () => new CancelRun($runs, $journal, new AgentAccount),
    estimate: fn () => new EstimateTask($agents, $router, $prices, $gateway, $runs),
    settings: fn () => new ChangeSettings($agents, $settings),
))->register();
```

| Route | Right |
|---|---|
| `GET /agents`, `GET /agents/{id}` | `adi_view` |
| `GET /status?since=…`: stop of all agents, runs by state since then, pending approvals, spending of the month | `adi_view` |
| `GET /runs` (`agent`, `status`, `from`, `to`, `page`, `per_page`), `GET /runs/{id}` | `adi_view` |
| `GET /runs?object_type=…&object_id=…`, the runs that changed an object | `adi_approve` |
| `GET /runs/{id}/changes`, `GET /approvals` | `adi_approve` |
| `POST /tasks` (`agent`, `inputs`, `dry_run`, `key`) | `adi_run_tasks` |
| `GET /tasks/agents`, `POST /tasks/estimate` (`agent`, `inputs`) | `adi_run_tasks` |
| `POST /agents/{id}/settings` (`enabled`, `schedule`, `budget`, `approval`; `null` gives a field back to the code) | `adi_manage_agents`, plus `adi_manage_budgets` for `budget` |
| `GET /runs?awaiting_apply=1`, dry runs whose changes wait | `adi_approve` |
| `POST /approvals/{id}/approve` (`comment`, `arguments` to approve others than asked), `POST /approvals/{id}/refuse` (`comment`) | `adi_approve` |
| `POST /approvals/{id}/preview` (`arguments`), what changed arguments would do | `adi_approve` |
| `POST /runs/{id}/apply`, `POST /runs/{id}/undo`, `POST /runs/{id}/cancel` | `adi_approve` |

What the admin changes is kept by a `SettingsStore` and applied by the registry, so give it one before agents are read:

```php
$settings = new WpdbSettingsStore($wpdb);
Adi::agents()->useSettings($settings);
```

A site that stops wiring the store goes back to what the code says, an agent switched off included.

The users of agents are refused everywhere, whatever their role. Without `adi_approve`, a run shows no inputs and no reason, and its events no arguments, results or reasons.

A task is given in the name of the signed in person, whose rights bound the run. The same task sent twice with the same `key` starts once.

A cancelled run stops before its next model call or tool call; what it already wrote stays until undone. On a site whose `Retention` is redacted, a run never shows its inputs.

Approving, refusing, applying, undoing and cancelling are for a person signed in to the site: a request authenticated by an application password, which an assistant may hold, is refused. `applicationPasswordsMayDecide: true` allows it. By default, access tokens of `pollora/oauth-server` do not reach these routes: it holds them to the routes they were issued for (use 0.2.1 or later).

## Stopping agents

`StopAgents` refuses new runs and cancels the waiting ones; a running run stops before its next call. A person with `adi_kill_switch` calls it through `RestKillSwitch` (`POST adi/v1/kill-switch` with `action` `stop` or `resume`, and optionally `agent`), and `KillSwitchCommand` adds `wp adi stop [<agent>]` and `wp adi resume [<agent>]`.

## Models and retention set from the admin

`EffectiveSettings` gives the models of each tier, the providers each kind of data may reach and the retention: a tier, a sensitivity or a retention set in code comes first; for the rest, what was saved applies. Route with `SettingsModelRouter`. Saved settings that cannot be read use no model and keep no content, and `retentionToPurge()` returns null: purge nothing then. `RestSiteSettings` gives `GET` and `POST adi/v1/settings` to those with `adi_manage_agents`.

## Agents created in the admin

A developer offers abilities to them in their meta, with the rights the user of an agent needs:

```php
'meta' => ['available_to_admin' => true, 'agent_capabilities' => ['edit_posts'], 'annotations' => [...]],
```

Install `AgentSchema`, give the registry `WpdbAuthoredAgentStore` with `useAuthored()`, and register `RestAuthoring` (`adi/v1/authoring`, `adi_manage_agents`). Every write of such an agent waits for a person. It never holds a right the person saving it lacks. The code wins: an agent it declares under the same id replaces the one of the admin. `ExportAgent::php()` writes one as code. `ADI_ADMIN_AUTHORING` locks creating and changing them; without it they are locked on a production site (`wp_get_environment_type()`).

## Testing agents

`Adi::fake()` runs your agents with the real runtime, on responses written in advance: no model is called, no ability runs, nothing is stored. It works without WordPress. The assertions need PHPUnit, which Pest brings.

```php
it('writes a title, and asks before deleting the draft it replaces', function (): void {
    $adi = Adi::fake([
        FakeResponse::toolCall('site/read-post', ['id' => 42]),
        FakeResponse::toolCall('site/delete-draft', ['id' => 41]),
        FakeResponse::json(['title' => 'A better title']),
    ])
        ->ability('site/read-post', ToolEffect::Reads, ['title' => 'Old title'])
        ->ability('site/delete-draft', ToolEffect::Destructive);

    $run = Adi::run(TitleWriter::class, ['post' => 42]);

    expect($run->status)->toBe(RunStatus::AwaitingApproval);
    Adi::assertAbilityCalled('site/read-post', fn (array $arguments): bool => $arguments === ['id' => 42]);
    Adi::assertRequestedApproval(TitleWriter::class, 'site/delete-draft');
    Adi::assertNothingWritten();

    expect($adi->approve($run)->status)->toBe(RunStatus::Completed);
    Adi::assertAbilityCalled('site/delete-draft');
    Adi::assertBudgetReserved(lessThan: 0.10);
});
```

- **Responses:** `FakeResponse::text()`, `json()`, `toolCall()` (add more calls to the same answer with `andToolCall()`) and `failure()`. Give one for each call the model will get: a test that runs out fails.
- **Abilities:** declare what each one does and what it answers. Pass `publishes:`, a boolean or a closure given the arguments, to test that a publication waits. Pass `reversible: false` for a write whose ability has no `preview()`, so that the test waits for approval as the site would. One registered on the site is described by its own annotations, whatever the test says. None is ever executed.
- **Assertions:** `assertAbilityCalled` and `assertAbilityNotCalled` look at the calls that would really have acted, so not at refused or dry-run ones. `assertNothingWritten` counts an ability of unknown effect as a write. `assertRequestedApproval` takes the id or the class of an agent. `assertBudgetReserved` checks the most a run had committed at once, spent and set aside, at 3 in and 15 out per million tokens unless you give `Adi::fake()` another price.
- **Decisions:** `$adi->approve($run)` and `$adi->refuse($run)` carry the run on.

Only `Adi::run()` goes through the fake: a `StartRun` or a `RunScheduler` your code wires keeps its own adapters. No right is checked, neither of the agent nor of who asks, and no input schema: a passing test does not show that the site would allow the call. Call `Adi::useRegistry(null)` between tests that declare agents.

## Packages

| Package | Role |
| --- | --- |
| `pollora/adi` (this repository) | Domain, runtime and WordPress adapters. No Laravel dependency. |
| [`pollora/adi-trainer`](https://github.com/Pollora/adi-trainer) | WordPress admin: tasks, approvals, journal, budgets, missions. |
| [`pollora/ai`](https://github.com/Pollora/ai) | Laravel integration: shared model gateway on `laravel/ai`, queue, Eloquent persistence. |

## Bundling it in a plugin

Two plugins of a site may each ship this package. `bootstrap.php` makes the newest copy serve both. Composer runs it once, so a plugin requires it itself, and reads no class of `Pollora\Adi` before `plugins_loaded`:

```php
require_once __DIR__.'/vendor/autoload.php';
require_once __DIR__.'/vendor/pollora/adi/bootstrap.php';
```

## Requirements (planned)

- PHP 8.3 or later
- WordPress 7.0 or later, for the AI Client and the Abilities API

## Contributing

This repository follows the [Pollora harness](https://github.com/Pollora/harness) (profile `core`). Before opening a pull request:

```bash
composer install
composer qa:fast
```

Agents working in this repository read [AGENTS.md](AGENTS.md).

## Missions

A mission carries several agents' tasks in the order you say. Declare it in code, fluently or on a class:

```php
Adi::mission('weekly-news')
    ->step('research', 'researcher')
    ->step('write', 'writer', after: ['research'], task: fn (array $results) => ['notes' => $results['research']])
    ->checkpoint('review', 'Publish this draft?', after: ['write'])
    ->step('publish', 'publisher', after: ['review']);
```

```php
#[Mission('weekly-news', label: 'Weekly news')]
final class WeeklyNews
{
    #[Step('researcher')]
    public function research(): array
    {
        return ['topic' => 'news'];
    }

    #[Step('writer', after: ['research'])]
    public function write(array $results): array
    {
        return ['notes' => $results['research']];
    }

    #[Checkpoint('Publish this draft?', after: ['write'])]
    public function review(): void {}
}
```

- A step waits for the steps named in `after`, declared before it. Steps that wait for nothing of each other run side by side.
- Without a task, a step is given the answers of the agents it waits for, looking past checkpoints. A step's method is given what all the steps before it answered, by id, and returns what its agent works on. Throw `InvalidStepResultException` to stop the mission: its message is shown, so put no content in it.
- Every step is an ordinary run: same rights as whoever started the mission, same budgets, approvals, journal and undo.
- A checkpoint waits for a person who may approve. With four eyes, whoever started the mission cannot approve it.
- A failed run, a refused checkpoint or a stopped agent ends the mission; its open runs are cancelled.
- A waiting mission holds no PHP process. [Neuron](https://github.com/neuron-core/neuron-ai)'s workflow engine keeps its pause in the database, signed with a key of the site.

Add `MissionDiscovery` to the discovery engine to find the classes. A mission declared wrong is left out, and `Adi::missions()->problems()` says why.

Wire it beside the runs:

```php
(new MissionSchema($wpdb))->install();

(new MissionScheduler($workflow, $advance, $store, new WordPressMissionWaker, $retention))->register();
```

`StartMission`, `DecideMission` and `UndoMission` start, decide, cancel and undo. In a dry run, checkpoints pass by themselves: nothing is written.

`RestMissions` puts them on the REST API under `adi/v1`:

| Route | Right |
|---|---|
| `GET /missions`, `GET /missions/{id}/diagram` (Mermaid) | `adi_view` |
| `POST /missions/{id}/start` (`dry_run`) | `adi_run_tasks` |
| `GET /mission-runs`, `GET /mission-runs/{uuid}` | `adi_view`; answers, reasons and why an action failed to `adi_approve`. Each step lists the `failures` of its run, and the list counts the `failed_actions` of each mission |
| `POST /mission-runs/{uuid}/checkpoints/{step}/approve` and `/refuse`, `/cancel`, `/undo` | `adi_approve`, a signed in person |

Undoing a mission undoes its runs from the one that ended last, and stops at the first that cannot be undone whole. Checking that a person may start a mission is the caller's job, as for a task.

## License

MIT. See [LICENSE](LICENSE).
