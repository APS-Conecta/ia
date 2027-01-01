<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia;

/**
 * The shapes the OCS API answers with, for openapi.json.
 *
 * @psalm-type IaFinding = array{
 *     kind: 'error'|'missing'|'unclear',
 *     where: string,
 *     quote: ?string,
 *     text: string,
 *     fix: string,
 * }
 *
 * @psalm-type IaOffHours = array{
 *     start: string,
 *     end: string,
 * }
 *
 * @psalm-type IaReviewItem = array{
 *     id: int,
 *     fileId: int,
 *     etag: string,
 *     name: string,
 *     state: 'waiting'|'working'|'done'|'failed',
 *     step: int,
 *     steps: int,
 *     offHours: bool,
 *     offHoursWindow: IaOffHours,
 *     error: ?string,
 *     requestedAt: int,
 *     origin: 'manual'|'action'|'flow',
 *     instructions: ?string,
 * }
 *
 * @psalm-type IaReview = IaReviewItem&array{
 *     findings: ?list<IaFinding>,
 * }
 *
 * @psalm-type IaGroup = array{
 *     id: string,
 *     name: string,
 * }
 *
 * @psalm-type IaSource = array{
 *     type: 'folder'|'file'|'calendar',
 *     id: string,
 *     name: string,
 * }
 *
 * @psalm-type IaPassage = array{
 *     quote: string,
 *     fileId: int,
 *     position: int,
 *     etag: string,
 *     name: string,
 *     folder: string,
 *     place: string,
 *     scanned: bool,
 *     date: string,
 *     age: 'newest'|'older'|null,
 * }
 *
 * @psalm-type IaStatement = array{
 *     text: string,
 *     sources: list<int>,
 *     label: ?string,
 * }
 *
 * @psalm-type IaCount = array{
 *     type: 'acta'|'protocolo'|'instructivo'|'informe'|'resolucion',
 *     team: ?array{id: int, name: ?string},
 *     year: ?int,
 *     folders: ?list<int>,
 *     total: int,
 *     teams: list<array{id: int, name: string, count: int}>,
 * }
 *
 * @psalm-type IaQuestion = array{
 *     id: int,
 *     question: string,
 *     searched: string,
 *     passages: list<IaPassage>,
 *     answer: array{state: 'none'|'waiting'|'working'|'done'|'failed'|'gone', ahead: ?int, statements: list<IaStatement>, note: ?IaStatement},
 *     count: ?IaCount,
 *     folders: ?list<string>,
 *     leftOut: list<string>,
 *     wordsOnly?: bool,
 * }
 *
 * @psalm-type IaWaitingCount = array{
 *     count: int,
 *     more: bool,
 * }
 *
 * @psalm-type IaWaitingDocuments = array{
 *     toPrepare: IaWaitingCount,
 *     toRead: IaWaitingCount,
 * }
 *
 * @psalm-type IaTopic = array{
 *     id: int,
 *     question: string,
 *     followUps: int,
 *     askedAt: int,
 * }
 *
 * @psalm-type IaSearchDocuments = array{
 *     ready: int,
 *     total: int,
 *     tonight: int,
 *     new: int,
 *     unread: int,
 * }
 *
 * @psalm-type IaSearchSettings = array{
 *     enabled: bool,
 *     groups: list<IaGroup>,
 *     documents: ?IaSearchDocuments,
 * }
 *
 * @psalm-type IaTeamFolder = array{
 *     id: int,
 *     path: string,
 *     responsible: ?string,
 *     protected: bool,
 *     manages: bool,
 * }
 *
 * @psalm-type IaUnreadFile = array{
 *     fileId: int,
 *     name: string,
 *     folder: string,
 *     reason: string,
 * }
 *
 * @psalm-type IaPassageText = array{
 *     before: string,
 *     quote: string,
 *     after: string,
 * }
 *
 * @psalm-type IaSchedule = array{
 *     kind: 'daily'|'weekly'|'monthly'|'sources',
 *     day: ?int,
 * }
 *
 * @psalm-type IaBulletinItem = array{
 *     id: int,
 *     name: string,
 *     role: 'editor'|'reader',
 * }
 *
 * @psalm-type IaBulletin = IaBulletinItem&array{
 *     editorGroup: IaGroup,
 *     sources: list<IaSource>,
 *     readers: list<IaGroup>,
 *     readsAsIa: bool,
 *     length: 'short'|'normal'|'detailed',
 *     instructions: string,
 *     schedule: IaSchedule,
 *     due: ?string,
 *     writing: ?IaWriting,
 * }
 *
 * @psalm-type IaAction = array{
 *     id: int,
 *     name: string,
 *     editorGroup: IaGroup,
 *     folder: array{id: string, name: string},
 *     instructions: string,
 * }
 *
 * @psalm-type IaDocumentItem = array{
 *     fileId: int,
 *     name: string,
 *     folder: string,
 *     status: 'read'|'scan'|'failed'|'unread',
 *     expires: ?string,
 *     review: ?array{id: int, findings: int},
 *     modifiedAt: int,
 * }
 *
 * @psalm-type IaAppearance = array{
 *     bulletin: array{id: int, name: string},
 *     edition: array{id: int, date: string},
 * }
 *
 * @psalm-type IaDocument = IaDocumentItem&array{
 *     summary: ?string,
 *     readAt: ?int,
 *     latestReview: ?IaReview,
 *     appearsIn: list<IaAppearance>,
 * }
 *
 * @psalm-type IaDocuments = array{
 *     documents: list<IaDocumentItem>,
 *     counts: array{all: int, changed: int, expiring: int, findings: int},
 * }
 *
 * @psalm-type IaFlowRule = array{
 *     id: int,
 *     name: string,
 *     instructions: string,
 * }
 *
 * @psalm-type IaEditionItem = array{
 *     id: int,
 *     date: string,
 *     late: bool,
 *     withdrawn: bool,
 * }
 *
 * @psalm-type IaWriting = array{
 *     date: string,
 *     step: int,
 *     steps: int,
 *     late: bool,
 * }
 *
 * @psalm-type IaEditionDocument = array{
 *     fileId: int,
 *     name: string,
 *     new: bool,
 *     status: 'read'|'scan'|'failed',
 *     summary: ?string,
 *     readAt: ?int,
 *     expires: ?string,
 * }
 *
 * @psalm-type IaMeeting = array{
 *     id: string,
 *     title: string,
 *     start: int,
 *     end: ?int,
 *     calendar: string,
 * }
 *
 * @psalm-type IaPersonalList = array{
 *     meetings: list<IaMeeting>,
 * }
 *
 * @psalm-type IaEditionSummary = IaEditionItem&array{
 *     bulletin: array{id: int, name: string},
 *     resumen: string,
 * }
 *
 * @psalm-type IaEdition = IaEditionSummary&array{
 *     correctedBy: ?string,
 *     changed: list<IaEditionDocument>,
 *     expiring: list<IaEditionDocument>,
 *     undated: list<IaEditionDocument>,
 *     unreadable: list<IaEditionDocument>,
 *     personal: IaPersonalList,
 * }
 *
 * @psalm-type IaParaTi = array{
 *     bulletins: list<IaBulletinItem>,
 *     editions: list<IaEditionSummary>,
 *     meetings: list<IaMeeting>,
 *     expiring: list<IaEditionDocument>,
 * }
 *
 * @psalm-type IaReadersPreview = array{
 *     readers: int,
 *     leftOut: list<array{id: string, name: string, sources: list<string>}>,
 * }
 *
 * @psalm-type IaLetterhead = array{
 *     name: string,
 *     logo: string,
 * }
 *
 * @psalm-type IaEscribaSettings = array{
 *     enabled: bool,
 *     groups: list<IaGroup>,
 *     letterhead: IaLetterhead,
 *     opensTheming: bool,
 * }
 *
 * @psalm-type IaModelSwitch = array{
 *     allowed: bool,
 *     offered: list<array{model: string, name: string, downloadGb: float}>,
 *     offList: bool,
 *     switch: ?array{model: string, name: string, step: 'waiting'|'download'|'check', progress: int, error: ?string},
 *     replaced: list<string>,
 * }
 *
 * @psalm-type IaListedGroup = array{
 *     id: string,
 *     name: string,
 *     fixed: bool,
 * }
 *
 * @psalm-type IaWhoUses = array{
 *     groups: ?list<IaListedGroup>,
 *     allowed: bool,
 * }
 *
 * @psalm-type IaAdminSettings = array{
 *     whoUses: IaWhoUses,
 *     administrators: list<IaGroup>,
 *     models: array{model: string, speech: string},
 *     modelSwitch: IaModelSwitch,
 *     editorGroups: list<IaGroup>,
 *     offHours: IaOffHours,
 *     timezone: string,
 *     escriba: IaEscribaSettings,
 * }
 *
 * @psalm-type IaModelHealth = array{
 *     state: 'up'|'down'|'unknown',
 *     since: ?int,
 *     answered: ?int,
 *     alerted: bool,
 *     provider: bool,
 * }
 *
 * @psalm-type IaRunItem = array{
 *     id: int,
 *     kind: 'manual'|'action'|'flow'|'edition'|'reading'|'acta'|'answer',
 *     name: ?string,
 *     date: ?string,
 *     error: ?string,
 *     at: int,
 * }
 *
 * @psalm-type IaPiece = array{
 *     sequence: int,
 *     offset: int,
 *     duration: int,
 *     state: 'transcribing'|'done'|'failed',
 *     text: ?string,
 * }
 *
 * @psalm-type IaActaFile = array{
 *     fileId: int,
 *     name: string,
 *     folder: string,
 * }
 *
 * @psalm-type IaEscribaMeetingItem = array{
 *     id: int,
 *     title: string,
 *     folder: int,
 *     state: 'recording'|'paused'|'interrupted'|'transcribing'|'writing'|'ready'|'finalizada',
 *     startedAt: int,
 *     endedAt: ?int,
 *     readyAt: ?int,
 *     keptUntil: ?int,
 *     endsBy: ?int,
 *     finalizedAt: ?int,
 *     finalizedBy: 'secretary'|'retention'|null,
 *     acta: ?IaActaFile,
 *     muted: list<array{offset: int, duration: ?int, mark: string}>,
 * }
 *
 * @psalm-type IaEscribaMeeting = array{
 *     id: int,
 *     title: string,
 *     folder: int,
 *     state: 'recording'|'paused'|'interrupted'|'transcribing'|'writing'|'ready'|'finalizada',
 *     startedAt: int,
 *     endedAt: ?int,
 *     readyAt: ?int,
 *     keptUntil: ?int,
 *     endsBy: ?int,
 *     finalizedAt: ?int,
 *     finalizedBy: 'secretary'|'retention'|null,
 *     acta: ?IaActaFile,
 *     muted: list<array{offset: int, duration: ?int, mark: string}>,
 *     pieces: list<IaPiece>,
 * }
 *
 * @psalm-type IaFolder = array{
 *     id: int,
 *     name: string,
 * }
 *
 * @psalm-type IaListedDocument = array{
 *     fileId: int,
 *     name: string,
 *     folder: string,
 *     type: 'acta'|'protocolo'|'instructivo'|'informe'|'resolucion'|'otro',
 *     corrected: bool,
 *     team: IaFolder,
 *     date: string,
 * }
 *
 * @psalm-type IaDocumentList = array{
 *     count: int,
 *     ofAnyType: int,
 *     types: array{acta: int, protocolo: int, instructivo: int, informe: int, resolucion: int, otro: int},
 *     teams: list<array{id: int, name: string, count: int}>,
 *     years: list<array{year: int, count: int}>,
 *     documents: list<IaListedDocument>,
 *     leftOut: list<string>,
 * }
 *
 * @psalm-type IaCarryOver = array{
 *     title: string,
 *     place: string,
 *     presides: string,
 *     attendees: string,
 *     folder: ?IaFolder,
 *     items: list<string>,
 *     notices: list<string>,
 * }
 *
 * @psalm-type IaDestination = array{
 *     id: int,
 *     folder: int,
 *     name: string,
 *     path: string,
 *     writable: bool,
 *     kind: 'sector'|'programa'|'unidad'|'equipo'|'instancia',
 *     team: ?array{id: string, name: string},
 *     manages: bool,
 * }
 *
 * @psalm-type IaRecordingsDisk = array{
 *     used: int,
 *     free: ?int,
 * }
 *
 * @psalm-type IaInterruptedMeeting = array{
 *     id: int,
 *     secretary: string,
 *     title: string,
 *     cutAt: int,
 *     recorded: int,
 *     endsBy: int,
 * }
 *
 * @psalm-type IaEstado = array{
 *     model: IaModelHealth,
 *     speech: IaModelHealth,
 *     waiting: array{manual: int, action: int, flow: int, edition: int, reading: int, acta: int, answer: int, pieces: int},
 *     disk: IaRecordingsDisk,
 *     lastDone: ?IaRunItem,
 *     failed: list<IaRunItem>,
 *     interrupted: list<IaInterruptedMeeting>,
 * }
 */
class ResponseDefinitions {
}
