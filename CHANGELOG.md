# Changelog

Versions are git tags (`v0.1.0`, `v0.2.0`), published on Packagist.

## Unreleased

## 0.4.0 — 2026-12-25

- **Budgets.** `#[Budget('money', 'amount')]`: a total shared by every tool naming it, not a ceiling per
  call. The maximum and the end date are set in `tool_guard.budgets`, both required; a budget nobody
  set refuses the call. Works on agent tools, MCP tools and behind the gateway. It only counts the tools
  that carry it: a path left without it (an email to a supplier, say) is not covered.
- **MCP gateway.** `tool-guard:gateway` stands in front of an MCP server you did not write: rules read from
  a configuration file, a fingerprint of each tool, a tool that appears, changes or gives the model orders
  cannot be called until a person trusts it, held calls run by the gateway once a human approves.
- **`#[AllowedValues]`.** An argument must be in a list (or match a pattern); otherwise refused, or held for a human.
- **Confirmation fatigue.** `max_approvals_per_hour` (off by default): past that many confirmations asked of one user in the hour, a call that would be held is refused instead of asked.
- **Code Mode.** A script chaining MCP calls meets the rules at every call (test and README).
- **Attack corpus.** The common manipulations replayed by the tests, with and without Tool Guard, and a mode
  that counts them against a real model.
- Docs: [From a manipulation to a rule](docs/attack-playbook.md), the common ways agents are talked into acting and the attribute that holds each act; install through the Symfony Flex recipe (recipes-contrib).
- Security: the locked dependencies of the demo and the tests updated on 2026-12-02, 12-03, 12-17 and 12-22; CI
  audits what a project installs today.

## 0.3.0 — 2026-11-08

- **Stop button.** `tool-guard:stop` / `tool-guard:resume`, and on the approvals page "Stop the agents"
  (recommended), one agent, one tool, or "Stop everything" (emergency). Checked before any rule, on
  every path, across every PHP process (`stops_file`, or your own `StopStore`). A stopped call never
  runs; it is journaled and dispatches `ToolCallRefused` ("all agents stopped by boss at …: why"). A
  held call in a stopped scope stays held and cannot be approved until the resume.
- **Stopping the AI does not stop the business.** `Invocation::HUMAN`: a call made by a person or the
  app's own code through `GuardedInvoker` keeps every attribute rule and the journal, is not bound by
  the agents' roles, and is only halted by "Stop everything".
- The stop state in `tool-guard:approvals`, `debug:tool-guard` and the profiler panel.
- `ToolGuardAssertions`: `stopToolGuard()`, `resumeToolGuard()`, `assertToolStopped()`.
- `docs/recommendations.md`: what the AI Act (art. 14), the ANSSI's recommendations for generative AI
  and the OWASP Top 10 for Agentic Applications recommend, the feature that helps implement each, and
  what Tool Guard does not cover.
- The demo shows a stop.

## 0.2.0 — 2026-11-01

- Exactly-once approvals: a request is claimed atomically before the tool runs; two approvers clicking at once run it once.
- Requests expire (`expire_after`, default 24 h) and `four_eyes`: nobody approves a call made for themselves.
- Observe mode (`mode: observe`): nothing is blocked, the journal records what would have been.
- Tool Guard panel in the Symfony profiler.
- `debug:tool-guard` lists every tool and its rules; `--fail-on-unguarded` for CI.
- `#[RateLimit]` counts with Symfony RateLimiter, under a lock when the app has one.
- Agents have their own role (`tool_guard.agents`): a call runs only if the user and the agent are allowed.
- `GuardedInvoker`: the same rules for any other execution layer; toolbox workflows are guarded at every step.
- Notifier emails carry a "Review the request" button; approvals page with a light/dark theme switch.

## 0.1.0 — 2026-10-31

First release: `#[Granted]`, `#[Limit]`, `#[RateLimit]`, `#[RequiresApproval]` on Symfony AI agent
tools and MCP tools; the approvals page, the console and ntfy; the hash-chained journal;
`ToolGuardAssertions`; the one-command demo.
