<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# 5. Recordings and Transcripts stay out of backups

Accepted, 2026-11-29 (grill for «Escriba Virtual», spec APS-Conecta/ia#53); where they live, by the owner's ruling of
2026-12-02 (APS-Conecta/ia#55).

A Recording and its Transcript live at most a day after their Acta is written, but the suite's nightly backup keeps
copies for up to six months (7 days, 4 weekly, 6 monthly). So «Escriba Virtual» keeps them as files in the home of the
Recordings account, never in the database, which the backup copies, and the suite's backup skips that one home
(gestion-aio#177). They survive restarts; a disk lost before the Acta is written loses that Meeting, which we accept over
keeping meeting audio in backups.

The Recordings account, `ia-grabaciones`, is created by «IA» when it is installed or upgraded and the account is missing
(`RecordingsAccount::run`, a repair step in `appinfo/info.xml`): disabled for login, with no quota. Each Piece's audio and
text are `<Meeting id>/<sequence number>.wav` and `.txt` in its Files (`Recordings`), and every Piece's
`core:audio2text` task carries the account as its user (`ModelGateway::transcribe`). Nextcloud 34's TaskProcessing
hands a task a file only when the task's user mounts it, and refuses any file on a task with no user
(`Manager::validateUserAccessToFile`). The Secretario's own files and quota stay untouched, and the Recordings show in
nobody's Files. «Finalizar» and the retention job delete a Meeting's folder there (`Meetings::finalize`,
`Meetings::finalizeKept`), and what is deleted in that home skips its trash bin (`RecordingsTrashListener::handle`).

## Considered Options

- No user on the task and the Recordings in «IA»'s app data: TaskProcessing refuses a file on a task with no user, and
  no user mounts app data.
- The Secretario on the task and the Recordings in a hidden folder of their own Files: it uses their quota, shows in Files
  when hidden files are shown, and the backup would have to skip a path pattern in every person's Files.

## Consequences

- One more account, disabled, shows in the admin's list of accounts.
- The suite's backup skips `data/ia-grabaciones/` (gestion-aio#177).
