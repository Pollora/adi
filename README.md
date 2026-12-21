# adi

<p>
  <a href="LICENSE"><img src="https://img.shields.io/github/license/Pollora/adi" alt="License"></a>
</p>

Autonomous AI agents for WordPress and Pollora. Agents are declared in code, run in the background under a dedicated user, stay within a budget, and leave a trace of every action. The ones that write ask a human first when they should.

> **Status: in design.** Nothing is released yet. The work is planned in five lots; follow them through the [milestones](https://github.com/Pollora/adi/milestones) and the epic issues.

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
- **Abilities as tools.** Agents act only through WordPress abilities they are allowed to use, under a dedicated `adi_agent` user.
- **Budgets** per site, agent, mission and step, reserved before every model call.
- **Model routing** from the task's profile: the code never names a model.
- **Missions** that chain several agents, built on the [Neuron AI](https://github.com/neuron-core/neuron-ai) workflow engine, with human checkpoints.
- **Dry-run and undo**: see the diff of what an agent would change, apply it, roll it back.
- **Security modes against prompt injection**, chosen per agent.
- **AI Act**: technical provenance, proof of human review, public notice when article 50 requires it.
- **Tests and evaluations**: fake models for unit tests, an anti-injection suite, evaluation datasets.

## Packages

| Package | Role |
| --- | --- |
| `pollora/adi` (this repository) | Domain, runtime and WordPress adapters. No Laravel dependency. |
| [`pollora/adi-trainer`](https://github.com/Pollora/adi-trainer) | WordPress admin: tasks, approvals, journal, budgets, missions. |
| [`pollora/ai`](https://github.com/Pollora/ai) | Laravel integration: shared model gateway on `laravel/ai`, queue, Eloquent persistence. |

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

## License

MIT. See [LICENSE](LICENSE).
