# Legal gate package («IA»'s release gate 1)

Status: **drafts for review. Nothing here is legal advice or a sign-off.**

The package covers «IA», the app that reviews documents and writes Bulletins with the suite's local Model (APS-Conecta/gestion-aio#164). Each file has a part for each app, and «IA»'s «Escriba Virtual» section, which records Meetings and writes their Actas, has its own part after «IA»'s (APS-Conecta/ia#68).

| File | For | What it is |
|---|---|---|
| `counsel-brief.md` | counsel | what the system does with personal data, the questions that need an answer, the options |
| `dpia-draft.md` | the data protection owner | a first Data Protection Impact Assessment built from the actual design and tests: data flows, risks, the controls that exist and where they are proven |
| `notice-draft.md` | counsel and the establishment | the staff notices (Spanish): «IA»'s and «Escriba Virtual»'s |
| `decision-record.md` | the establishment | the form that records the decisions and the references |

How the gate closes: the owners review the drafts, change what is wrong, sign the decision record outside this repository (or attach its reference), and someone with authority gives the references to the maintainer, who copies them into the table in `decision-record.md`, which records «IA»'s release gate 1 (APS-Conecta/gestion-aio#162, #164). The «IA» and «Escriba Virtual» rows, filled the same way, close APS-Conecta/gestion-aio#164, release gate 1 of «IA».
