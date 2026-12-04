# AI notes

Tools I used: Claude (claude.ai), as a tutor and to write most of the code. I ran every command myself and checked the results. No other AI tools.

## The 3 prompts that mattered most

### 1. "Explain the task step by step"
What I asked: to explain the brief in Russian, step by step, because I'm new to coding.
What it gave me: a full technical breakdown of the five requirements, then a plan and a diagram of one event's path.
What I kept, changed or threw away, and why: at first I understood almost nothing. I changed how we worked: for every choice, explain *what*, *why*, *the alternatives*, and *one sentence I can say*. And from the second day: **I decide first, then the AI writes the code.** I kept the plan and the diagram.

### 2. "Let's do the task as an information security specialist", then "which laws and standards should my choices rely on?"
What I asked: to approach the task from my own field, and to base every choice on a published norm, not on opinion.
What it gave me: a threat model (spoofing, tampering, replay, disclosure, secret leak, DoS, redirects, excess data) and sources: UK GDPR, the ICO guide, the OWASP Webhook Security Cheat Sheet, RFC 9110 and RFC 6585.
What I kept, changed or threw away, and why: I kept the threat model and turned it into a traceability matrix (code → brief → threat → norm → check), now in [SECURITY.md](SECURITY.md). I decided not to ask Drimify for its internal security policy, because it may be confidential: I treat the brief as my security requirements and fill the gaps with these norms. Then I asked the AI to **check every reference against the original documents** (see below).

### 3. "Explain each error with an example, so I can decide"
What I asked: before writing the retry code, to explain 500, 503, timeout, 429, 404, 401 and 400 with concrete examples, and what RFC 9110 says about each.
What it gave me: one scenario per code: what happens if we retry, and if we don't.
What I kept, changed or threw away, and why: I made the decisions myself: retry 5xx, timeouts and 429; never retry 401 or 400; and for 404 a single retry, because the standard says it may be temporary. The AI pointed out two limits from the brief (/flaky needs 3 attempts, /slow allows 3 a minute), and I accepted 3 attempts. Then it wrote `deliver.php` and `test_policy.php`, and I ran them against /flaky, /fail and /slow.

## One thing the AI got wrong

What it was, and how I noticed: **imprecise references.** The first version of SECURITY.md cited "OWASP" for things that are not in the OWASP Webhook cheat sheet: failing closed, prepared statements, a 5-second timeout, and the cap on Retry-After. It looked convincing. I asked for every reference to be checked against the original text, and that check found the gaps. Then I re-checked the references myself in the original documents (UK GDPR on legislation.gov.uk, the OWASP cheat sheets, RFC 9110 and RFC 6585). Now each line names the exact source (the right OWASP cheat sheet, the brief, or "my decision"), and the check also found two better legal grounds: UK GDPR art. 32(1)(a) and 32(1)(d).

## Where I didn't use AI, and why

- **Decisions.** Fail closed when the secret is missing; which errors to retry; one retry for 404; SQLite for the log; a private repo until Drimify said it could be public. The AI offered options and explained them; I chose. These are the choices I have to defend.
- **Judgement about people and context.** Not asking for an internal security policy; making my kick-off questions simpler and more logical than the AI's first version.
- **Running and checking.** I ran every command and checked results on both sides: my output and Drimify's request log (`signature valid`, `401`, `400`).
- **Checking the norms.** I read the referenced articles and sections in the original documents myself, so that every reference in SECURITY.md says what the source really says.
