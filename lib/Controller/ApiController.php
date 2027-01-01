<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Controller;

use OCA\Ia\Access\Access;
use OCA\Ia\Access\TeamFolders;
use OCA\Ia\Action\Actions;
use OCA\Ia\AppInfo\Application;
use OCA\Ia\Bulletin\Bulletins;
use OCA\Ia\Bulletin\Editions;
use OCA\Ia\Bulletin\ParaTi;
use OCA\Ia\Document\Documents;
use OCA\Ia\Escriba\ActaFile;
use OCA\Ia\Escriba\Destinations;
use OCA\Ia\Escriba\Meetings;
use OCA\Ia\Escriba\StillRecording;
use OCA\Ia\Flow\FlowRules;
use OCA\Ia\Forbidden;
use OCA\Ia\Model\Engine;
use OCA\Ia\Model\ModelSwitch;
use OCA\Ia\Refused;
use OCA\Ia\ResponseDefinitions;
use OCA\Ia\Review\Reviews;
use OCA\Ia\Run\Estado;
use OCA\Ia\Search\Answers;
use OCA\Ia\Search\DocumentList;
use OCA\Ia\Search\DocumentListFile;
use OCA\Ia\Search\Search;
use OCA\Ia\Search\Section;
use OCA\Ia\Settings\Admin;
use OCA\Ia\Settings\Settings;
use OCA\Ia\Unavailable;
use OCA\Ia\Withdrawn;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\OCSController;
use OCP\Files\NotFoundException;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * «IA» over OCS, the API its own pages read (gestion-aio#162, API contract). Consumers send
 * `OCS-APIRequest: true`, which is also the CSRF protection, and get the OCS envelope back.
 * Every route answers 403 to whoever doesn't use «IA» (AccessMiddleware), is attribute-routed and rate-limited, and is
 * either open to anyone who does, each action checking who may see what, or for those who administer «IA» alone, admins and the groups Settings\Admin
 * is delegated to, but for the Model switch, for admins alone (MetadataTest holds all of it).
 *
 * @psalm-import-type IaAction from ResponseDefinitions
 * @psalm-import-type IaDocument from ResponseDefinitions
 * @psalm-import-type IaDocuments from ResponseDefinitions
 * @psalm-import-type IaDocumentList from ResponseDefinitions
 * @psalm-import-type IaFlowRule from ResponseDefinitions
 * @psalm-import-type IaAdminSettings from ResponseDefinitions
 * @psalm-import-type IaBulletin from ResponseDefinitions
 * @psalm-import-type IaBulletinItem from ResponseDefinitions
 * @psalm-import-type IaEdition from ResponseDefinitions
 * @psalm-import-type IaEditionItem from ResponseDefinitions
 * @psalm-import-type IaReadersPreview from ResponseDefinitions
 * @psalm-import-type IaGroup from ResponseDefinitions
 * @psalm-import-type IaOffHours from ResponseDefinitions
 * @psalm-import-type IaParaTi from ResponseDefinitions
 * @psalm-import-type IaReview from ResponseDefinitions
 * @psalm-import-type IaReviewItem from ResponseDefinitions
 * @psalm-import-type IaEstado from ResponseDefinitions
 * @psalm-import-type IaEscribaMeeting from ResponseDefinitions
 * @psalm-import-type IaEscribaMeetingItem from ResponseDefinitions
 * @psalm-import-type IaPiece from ResponseDefinitions
 * @psalm-import-type IaCarryOver from ResponseDefinitions
 * @psalm-import-type IaDestination from ResponseDefinitions
 * @psalm-import-type IaQuestion from ResponseDefinitions
 * @psalm-import-type IaPassageText from ResponseDefinitions
 * @psalm-import-type IaSearchSettings from ResponseDefinitions
 * @psalm-import-type IaWaitingDocuments from ResponseDefinitions
 * @psalm-import-type IaTeamFolder from ResponseDefinitions
 * @psalm-import-type IaTopic from ResponseDefinitions
 * @psalm-import-type IaUnreadFile from ResponseDefinitions
 */
#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
class ApiController extends OCSController {
	/** Reads: a ceiling against a runaway client, not a quota. */
	private const READ_LIMIT = 120;
	/** Reviews asked for: each one is work for the Model. */
	private const REVIEW_LIMIT = 30;
	/** Questions asked: a ceiling against a runaway client. */
	private const SEARCH_LIMIT = 30;
	/** Settings saved: a ceiling against a runaway client. */
	private const WRITE_LIMIT = 30;
	/** Pieces uploaded: one every 10 to 30 s while recording, those kept offline all at once after. */
	private const PIECE_LIMIT = 120;
	/** Groups «Configuración»'s picker offers per search. */
	private const GROUPS_SHOWN = 20;
	private const PERIOD = 60;
	private const NOT_FOUND = 'No encontramos ese documento, o ya no puedes abrirlo.';
	private const NO_BULLETIN = 'No encontramos ese boletín.';
	private const NO_ACTION = 'No encontramos esa acción automática.';
	private const NO_EDITION = 'No encontramos esa edición, o ya no puedes leerla.';
	private const NO_DOCUMENT = 'No encontramos ese documento entre los que vigilan tus grupos editores, o ya no puedes abrirlo.';
	private const NO_RUN = 'No encontramos ese trabajo.';
	private const NO_MEETING = 'No encontramos esa reunión.';
	private const NO_DESTINATION = 'No encontramos ese destino.';
	private const NO_TEAM_FOLDER = 'No encontramos esa carpeta, o ya no puedes abrirla.';
	private const NO_QUESTION = 'Esta pregunta ya no está. Pregunta de nuevo.';
	private const NO_SEARCH = '«Buscar en documentos» no está disponible para ti. Pide a quien administra «IA» que te lo active.';
	private const NO_PASSAGE = 'Este texto cambió o ya no puedes abrirlo. Busca de nuevo.';

	public function __construct(
		IRequest $request,
		private IUserSession $session,
		private Reviews $reviews,
		private Access $access,
		private Settings $settings,
		private IGroupManager $groups,
		private Bulletins $bulletins,
		private Editions $editions,
		private Actions $actions,
		private ParaTi $paraTi,
		private Estado $estado,
		private FlowRules $flowRules,
		private Documents $documents,
		private Meetings $meetings,
		private Destinations $destinations,
		private ActaFile $actaFile,
		private ModelSwitch $modelSwitch,
		private Engine $engine,
		private Search $search,
		private Answers $answers,
		private Section $section,
		private TeamFolders $teamFolders,
		private DocumentList $documentList,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * «Para ti», the caller's start page: the Bulletins they read, the latest Edition of each, and
	 * those Editions' Personal lists and protocols about to expire, merged
	 *
	 * @return DataResponse<Http::STATUS_OK, IaParaTi, array{}>
	 *
	 * 200: The caller's «Para ti»; empty lists when they read no Bulletin
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/para-ti')]
	public function paraTi(): DataResponse {
		return new DataResponse($this->paraTi->of($this->user()));
	}

	/**
	 * «Revisiones»: the caller's own Reviews and the automatic ones, of files they can still open, newest first
	 *
	 * @return DataResponse<Http::STATUS_OK, array{reviews: list<IaReviewItem>}, array{}>
	 *
	 * 200: The Reviews
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/reviews')]
	public function reviews(): DataResponse {
		return new DataResponse(['reviews' => $this->reviews->all($this->user())]);
	}

	/**
	 * Review a document the caller can open
	 *
	 * A short document is reviewed now, a longer one in Off hours; the caller is notified when the
	 * report is ready. A document the caller already has a Review of answers that Review, asked
	 * again when it failed or the document changed.
	 *
	 * @param int $fileId The document's file id
	 * @param string $instructions What the Review should also check, up to 1000 characters; '' for none
	 * @return DataResponse<Http::STATUS_CREATED|Http::STATUS_OK, array{review: IaReview, start: 'now'|'offHours'}, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: A new Review, under way or waiting for Off hours
	 * 200: The caller's Review of this document
	 * 404: The caller can't open the document
	 * 422: «IA» can't read this document: its format, a scan, a damaged or protected file, or the «Recursos Humanos» folder holds it; or the instructions are too long
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::REVIEW_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/reviews')]
	public function createReview(int $fileId, string $instructions = ''): DataResponse {
		try {
			['created' => $created] = $answer = $this->reviews->create($this->user(), $fileId, $instructions);
			return new DataResponse(['review' => $answer['review'], 'start' => $answer['start']], $created ? Http::STATUS_CREATED : Http::STATUS_OK);
		} catch (NotFoundException) {
			return new DataResponse(['message' => self::NOT_FOUND], Http::STATUS_NOT_FOUND);
		} catch (Refused $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}

	/**
	 * One of the caller's Reviews, or an automatic one of a file they can open, with its report once it is ready
	 *
	 * @param int $id The Review's id
	 * @return DataResponse<Http::STATUS_OK, array{review: IaReview}, array{}>|DataResponse<Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: The Review
	 * 404: No such Review of the caller's, nor an automatic one, or they can't open its document any more
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/reviews/{id}')]
	public function review(int $id): DataResponse {
		try {
			return new DataResponse(['review' => $this->reviews->one($this->user(), $id)]);
		} catch (NotFoundException) {
			return new DataResponse(['message' => self::NOT_FOUND], Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Review again the current version of a Review's document
	 *
	 * @param int $id The Review's id
	 * @return DataResponse<Http::STATUS_OK, array{review: IaReview, start: 'now'|'offHours'}, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The Review, under way again or waiting for Off hours
	 * 404: No such Review of the caller's, or they can't open its document any more
	 * 422: The Review is still under way, or «IA» can't read the document: its format, a scan, or a damaged or protected file
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::REVIEW_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/reviews/{id}/again')]
	public function reviewAgain(int $id): DataResponse {
		try {
			return new DataResponse($this->reviews->again($this->user(), $id));
		} catch (NotFoundException) {
			return new DataResponse(['message' => self::NOT_FOUND], Http::STATUS_NOT_FOUND);
		} catch (Refused $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}

	/**
	 * The caller as «IA» sees them: the Editor groups they belong to, none for anyone who isn't an
	 * Editor, whether they administer «IA» (an admin, or a group Settings\Admin is delegated to),
	 * whether «Escriba Virtual» shows (it is on for them and a provider takes the Speech model's tasks)
	 * and whether «Buscar en documentos» does (it is on for them and the suite has its reader and Elasticsearch)
	 *
	 * @return DataResponse<Http::STATUS_OK, array{editorGroups: list<IaGroup>, admin: bool, escriba: bool, search: bool}, array{}>
	 *
	 * 200: The caller's Editor groups, whether they administer «IA», and whether «Escriba Virtual» and «Buscar en documentos» show
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/me')]
	public function me(): DataResponse {
		return new DataResponse([
			'editorGroups' => $this->named($this->access->editorGroups($this->user())),
			'admin' => $this->access->admin($this->user()),
			'escriba' => $this->meetings->offered($this->user()),
			'search' => $this->settings->searches() && $this->access->search($this->user()),
		]);
	}

	/**
	 * «Configuración»'s «General» and «Escriba Virtual»: the groups that use «IA» beside Nextcloud's admins (null while there is no list and everybody does), those that can't be removed, and whether the caller may change them, who administers «IA», the Editor groups, Off hours and the timezone they are read in, the names of the Model and the Speech model, the Models this server offers and the switch between them, and who uses «Escriba Virtual», with the Letterhead from theming and whether the caller can open theming
	 *
	 * @return DataResponse<Http::STATUS_OK, IaAdminSettings, array{}>
	 *
	 * 200: The settings
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/admin/settings')]
	public function adminSettings(): DataResponse {
		return new DataResponse($this->adminView());
	}

	/**
	 * Save the Editor groups and Off hours
	 *
	 * @param list<string> $editorGroups The Editor groups' ids
	 * @param IaOffHours $offHours When Off hours start and end, as HH:MM in the server's timezone
	 * @return DataResponse<Http::STATUS_OK, IaAdminSettings, array{}>|DataResponse<Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The settings, saved
	 * 422: A group doesn't exist or an hour isn't one
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/admin/settings')]
	public function saveAdminSettings(array $editorGroups, array $offHours): DataResponse {
		try {
			$this->settings->save($editorGroups, $offHours);
		} catch (Refused $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		return new DataResponse($this->adminView());
	}

	/**
	 * Change the groups that use «IA» beside Nextcloud's admins; the first save starts the list, and from then on nobody else does. For Dirección, Subdirección and Nextcloud's admins, among those who administer «IA»
	 *
	 * @param list<string> $groups The groups' ids
	 * @return DataResponse<Http::STATUS_OK, IaAdminSettings, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The settings, saved
	 * 403: The caller is neither of Dirección or Subdirección nor a Nextcloud admin
	 * 422: A group it adds doesn't exist, or the list leaves someone of Dirección or Subdirección without access
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/admin/ia-groups')]
	public function saveIaGroups(array $groups): DataResponse {
		return $this->refusable(function () use ($groups): DataResponse {
			if (!$this->changesWhoUses()) {
				throw new Forbidden('Lo cambian Dirección, Subdirección y Administración.');
			}
			$this->settings->saveIaGroups($groups);
			return new DataResponse($this->adminView());
		});
	}

	/**
	 * Switch the Model to another this server offers: a background job downloads it, has it answer and points «IA» at it, and the replaced one is deleted once nothing asks it. For Nextcloud's admins alone
	 *
	 * @param string $model The tag of one of the Models offered
	 * @return DataResponse<Http::STATUS_OK, IaAdminSettings, array{}>|DataResponse<Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The settings, with the switch waiting to start
	 * 422: This server doesn't offer that Model, it is in use, or another switch is under way
	 */
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/admin/model')]
	public function switchModel(string $model): DataResponse {
		return $this->refusable(function () use ($model): DataResponse {
			$this->modelSwitch->start($model);
			return new DataResponse($this->adminView());
		});
	}

	/**
	 * Whether the Engine has the Model in use loaded with nothing of it on the server's graphics card
	 *
	 * @return DataResponse<Http::STATUS_OK, array{unused: bool}, array{}>
	 *
	 * 200: False also without a card, with the Model not loaded or when the Engine doesn't answer
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/admin/gpu')]
	public function gpu(): DataResponse {
		return new DataResponse(['unused' => $this->engine->gpuUnused()]);
	}

	/**
	 * Turn «Escriba Virtual» on or off and limit it to groups
	 *
	 * @param bool $enabled Whether «Escriba Virtual» is on
	 * @param list<string> $groups The ids of the groups it is limited to; none for everyone who uses «IA»
	 * @return DataResponse<Http::STATUS_OK, IaAdminSettings, array{}>|DataResponse<Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The settings, saved
	 * 422: A group doesn't exist
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/admin/escriba')]
	public function saveEscribaSettings(bool $enabled, array $groups): DataResponse {
		try {
			$this->settings->saveEscriba($enabled, $groups);
		} catch (Refused $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		return new DataResponse($this->adminView());
	}

	/**
	 * «Configuración»'s «Buscar en documentos»: whether it is on, the groups it is limited to, and how many of its documents are ready, wait for Off hours, are new or changed, and could not be read
	 *
	 * @return DataResponse<Http::STATUS_OK, IaSearchSettings, array{}>
	 *
	 * 200: The settings; its documents are null when Elasticsearch doesn't answer
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/admin/search')]
	public function searchSettings(): DataResponse {
		return new DataResponse($this->searchView());
	}

	/**
	 * Turn «Buscar en documentos» on or off and limit it to groups; an answer in line for someone who can no longer use it is not written
	 *
	 * @param bool $enabled Whether «Buscar en documentos» is on
	 * @param list<string> $groups The ids of the groups it is limited to; none for everyone who uses «IA»
	 * @return DataResponse<Http::STATUS_OK, IaSearchSettings, array{}>|DataResponse<Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The settings, saved
	 * 422: A group doesn't exist
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/admin/search')]
	public function saveSearchSettings(bool $enabled, array $groups): DataResponse {
		return $this->refusable(function () use ($enabled, $groups): DataResponse {
			$this->section->save($enabled, $groups);
			return new DataResponse($this->searchView());
		});
	}

	/**
	 * «Ver por revisar»: the files «Buscar en documentos» could not read, each with its reason
	 *
	 * @return DataResponse<Http::STATUS_OK, array{files: list<IaUnreadFile>, hidden: int}, array{}>
	 *
	 * 200: Those the caller can open now, by name, and how many the others are
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/admin/search/unread')]
	public function unreadFiles(): DataResponse {
		return new DataResponse($this->section->unread($this->user()));
	}

	/**
	 * «Leer de nuevo»: put every file «Buscar en documentos» could not read back in line, those the caller can't open too
	 *
	 * @return DataResponse<Http::STATUS_OK, IaSearchSettings, array{}>
	 *
	 * 200: Back in line; the settings, with how its documents are now
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/admin/search/unread/again')]
	public function readUnreadAgain(): DataResponse {
		$this->section->readAgain();
		return new DataResponse($this->searchView());
	}

	/**
	 * «Carpetas»: the team folders the caller can open, each with who is responsible for it, by role, and whether «IA» reads it by itself
	 *
	 * @return DataResponse<Http::STATUS_OK, array{folders: list<IaTeamFolder>}, array{}>
	 *
	 * 200: The folders, by path; the «Recursos Humanos» folder is always protected and has nobody responsible
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/admin/folders')]
	public function teamFolders(): DataResponse {
		return new DataResponse(['folders' => $this->teamFolders->visible($this->user())]);
	}

	/**
	 * Protect a team folder, so that «IA» doesn't read it by itself for anybody, or allow it. For whoever is responsible for it, Dirección and Subdirección, among those who administer «IA»
	 *
	 * @param int $id The folder's file id
	 * @param bool $protected Whether it is protected
	 * @return DataResponse<Http::STATUS_OK, array{folders: list<IaTeamFolder>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_SERVICE_UNAVAILABLE, array{message: string}, array{}>
	 *
	 * 200: The folders the caller can open, as they are now
	 * 403: The caller is neither responsible for it nor of Dirección or Subdirección
	 * 404: No such team folder, or one the caller can't open
	 * 422: The «Recursos Humanos» folder, which is always protected
	 * 503: Somebody else's change is taking too long
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/admin/folders/{id}')]
	public function protectTeamFolder(int $id, bool $protected): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['folders' => $this->teamFolders->change($this->user(), $id, $protected)]), self::NO_TEAM_FOLDER);
	}

	/**
	 * «Estado»: whether the Model and the Speech model answer, the work in line by kind and the Pieces being transcribed, the last Run that ended well, the failed Runs, newest first, with their last error, the space the Recordings take and that is free on their disk, and the Interrumpida Meetings, the one cut longest ago first, without their content
	 *
	 * @return DataResponse<Http::STATUS_OK, IaEstado, array{}>
	 *
	 * 200: «IA»'s health
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/admin/estado')]
	public function adminEstado(): DataResponse {
		return new DataResponse($this->estado->view());
	}

	/**
	 * «Reintentar»: put a failed Run back in line, from its last finished step
	 *
	 * @param int $id The Run's id
	 * @return DataResponse<Http::STATUS_OK, IaEstado, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: Back in line; «IA»'s health now
	 * 404: No such Run
	 * 422: It hasn't failed, or a newer Edition of its Bulletin has passed it
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/admin/runs/{id}/retry')]
	public function retryRun(int $id): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse($this->estado->retry($id)), self::NO_RUN);
	}

	/**
	 * «Terminar y escribir el acta» from «Estado»: end an Interrumpida Meeting at its page's last heartbeat and have its Acta written, whoever its Secretario is
	 *
	 * @param int $id The Meeting's id
	 * @return DataResponse<Http::STATUS_OK, IaEstado, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: Ended; «IA»'s health now
	 * 404: No such Meeting
	 * 422: It is not Interrumpida
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/admin/meetings/{id}/end')]
	public function endInterruptedMeeting(int $id): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse($this->estado->endMeeting($id)), self::NO_MEETING);
	}

	/**
	 * «Borrar grabación» from «Estado»: delete an Interrumpida Meeting with its Recording and Transcript, for good, and write no Acta
	 *
	 * @param int $id The Meeting's id
	 * @return DataResponse<Http::STATUS_OK, IaEstado, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: Deleted; «IA»'s health now
	 * 404: No such Meeting
	 * 422: It is not Interrumpida
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/admin/meetings/{id}')]
	public function eraseInterruptedMeeting(int $id): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse($this->estado->eraseMeeting($id)), self::NO_MEETING);
	}

	/**
	 * The groups whose name or id holds the search, for «Configuración»'s group picker
	 *
	 * @param string $search What the admin typed
	 * @return DataResponse<Http::STATUS_OK, array{groups: list<IaGroup>}, array{}>
	 *
	 * 200: Up to 20 groups
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/admin/groups')]
	public function adminGroups(string $search = ''): DataResponse {
		return new DataResponse(['groups' => $this->found($search)]);
	}

	/**
	 * «Boletines»: the Bulletins the caller edits or reads, by name
	 *
	 * @return DataResponse<Http::STATUS_OK, array{bulletins: list<IaBulletinItem>}, array{}>
	 *
	 * 200: The caller's Bulletins
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/bulletins')]
	public function bulletins(): DataResponse {
		return new DataResponse(['bulletins' => $this->bulletins->all($this->user())]);
	}

	/**
	 * Create a Bulletin for one of the caller's Editor groups
	 *
	 * @param string $name The Bulletin's name
	 * @param string $editorGroup The Editor group that owns it, one of the caller's
	 * @param list<array{type: string, id: string}> $sources Folders, documents and calendars the whole Editor group can open
	 * @param list<string> $readers The Reader groups' ids
	 * @param array{kind: string, day?: ?int} $schedule When its Editions are due
	 * @param ?bool $readsAsIa Whether its Run reads its Sources as the IA account (ADR 0007)
	 * @param ?string $length How long its Resumen is: 'short', 'normal' or 'detailed'; one made without it is 'normal'
	 * @param ?string $instructions What its Editors ask of the Resumen besides, up to 1000 characters; '' for nothing
	 * @return DataResponse<Http::STATUS_CREATED, array{bulletin: IaBulletin}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The Bulletin
	 * 403: The Editor group isn't one of the caller's
	 * 422: A field isn't one, a Source is in the «Recursos Humanos» folder or a protected one, or a member of the Editor group can't open a Source
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/bulletins')]
	public function createBulletin(string $name, string $editorGroup, array $sources, array $readers, array $schedule, ?bool $readsAsIa = null, ?string $length = null, ?string $instructions = null): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse([
			'bulletin' => $this->bulletins->create($this->user(), ['name' => $name, 'editorGroup' => $editorGroup, 'sources' => $sources, 'readers' => $readers, 'schedule' => $schedule, 'readsAsIa' => $readsAsIa, 'length' => $length, 'instructions' => $instructions]),
		], Http::STATUS_CREATED));
	}

	/**
	 * Who a Bulletin with these Sources and Reader groups reaches, for an Editor setting one up
	 *
	 * @param list<array{type: string, id: string}> $sources The Sources
	 * @param list<string> $readers The Reader groups' ids
	 * @return DataResponse<Http::STATUS_OK, IaReadersPreview, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: How many Readers it reaches, and who is left out because they can't open a Source
	 * 403: The caller is no Editor
	 * 422: A field isn't one, or a Source is in the «Recursos Humanos» folder or a protected one
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/bulletins/preview')]
	public function previewBulletin(array $sources, array $readers): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse($this->bulletins->preview($this->user(), ['sources' => $sources, 'readers' => $readers])));
	}

	/**
	 * One Bulletin the caller edits or reads, with when its next Edition is due
	 *
	 * @param int $id The Bulletin's id
	 * @return DataResponse<Http::STATUS_OK, array{bulletin: IaBulletin}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: The Bulletin
	 * 403: The caller neither edits nor reads it
	 * 404: No such Bulletin
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/bulletins/{id}')]
	public function bulletin(int $id): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['bulletin' => $this->bulletins->one($this->user(), $id)]));
	}

	/**
	 * Change a Bulletin of the caller's Editor group: its name, Sources, Readers, schedule, length and instructions
	 *
	 * @param int $id The Bulletin's id
	 * @param string $name The Bulletin's name
	 * @param list<array{type: string, id: string}> $sources Folders, documents and calendars the whole Editor group can open
	 * @param list<string> $readers The Reader groups' ids
	 * @param array{kind: string, day?: ?int} $schedule When its Editions are due
	 * @param ?bool $readsAsIa Whether its Run reads its Sources as the IA account (ADR 0007); a change that sends none keeps it as it is
	 * @param ?string $length How long its Resumen is: 'short', 'normal' or 'detailed'; a change that sends none keeps it as it is
	 * @param ?string $instructions What its Editors ask of the Resumen besides, up to 1000 characters, '' for nothing; a change that sends none keeps them as they are
	 * @return DataResponse<Http::STATUS_OK, array{bulletin: IaBulletin}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The Bulletin, changed
	 * 403: The caller isn't in its Editor group
	 * 404: No such Bulletin
	 * 422: A field isn't one, a Source is in the «Recursos Humanos» folder or a protected one, or a member of the Editor group can't open a Source
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/bulletins/{id}')]
	public function changeBulletin(int $id, string $name, array $sources, array $readers, array $schedule, ?bool $readsAsIa = null, ?string $length = null, ?string $instructions = null): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse([
			'bulletin' => $this->bulletins->change($this->user(), $id, ['name' => $name, 'sources' => $sources, 'readers' => $readers, 'schedule' => $schedule, 'readsAsIa' => $readsAsIa, 'length' => $length, 'instructions' => $instructions]),
		]));
	}

	/**
	 * Delete a Bulletin of the caller's Editor group
	 *
	 * @param int $id The Bulletin's id
	 * @return DataResponse<Http::STATUS_OK, array{}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: Deleted
	 * 403: The caller isn't in its Editor group
	 * 404: No such Bulletin
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/bulletins/{id}')]
	public function deleteBulletin(int $id): DataResponse {
		return $this->refusable(function () use ($id): DataResponse {
			$this->bulletins->delete($this->user(), $id);
			return new DataResponse([]);
		});
	}

	/**
	 * A Bulletin's published Editions that the caller can see: those whose every file still there
	 * they can open
	 *
	 * @param int $id The Bulletin's id
	 * @return DataResponse<Http::STATUS_OK, array{editions: list<IaEditionItem>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: Its Editions, newest first
	 * 403: The caller neither edits nor reads it
	 * 404: No such Bulletin
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/bulletins/{id}/editions')]
	public function editions(int $id): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['editions' => $this->editions->all($this->user(), $id)]));
	}

	/**
	 * An Edition: its Resumen, written by AI ('' when no document could be read), its sections, each
	 * document with its Reading, and the caller's Personal list
	 *
	 * @param int $id The Edition's id
	 * @return DataResponse<Http::STATUS_OK, array{edition: IaEdition}, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_GONE, array{message: string}, array{}>
	 *
	 * 200: The Edition; for its Editors, also one they withdrew
	 * 404: No such Edition, it isn't published yet, or the caller can't see it
	 * 410: Its Editors withdrew it
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/editions/{id}')]
	public function edition(int $id): DataResponse {
		try {
			return new DataResponse(['edition' => $this->editions->one($this->user(), $id)]);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => self::NO_EDITION], Http::STATUS_NOT_FOUND);
		} catch (Withdrawn $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_GONE);
		}
	}

	/**
	 * Correct an Edition's Resumen, as an Editor of its Bulletin: its Readers see who corrected it
	 *
	 * @param int $id The Edition's id
	 * @param string $resumen The corrected Resumen
	 * @return DataResponse<Http::STATUS_OK, array{edition: IaEdition}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: Corrected
	 * 403: The caller isn't one of its Bulletin's Editors
	 * 404: No such Edition, it isn't published yet, or the caller can't see it
	 * 422: The Resumen is empty
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/editions/{id}')]
	public function correctEdition(int $id, string $resumen): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['edition' => $this->editions->correct($this->user(), $id, $resumen)]), self::NO_EDITION);
	}

	/**
	 * Withdraw an Edition, as an Editor of its Bulletin: at once from its Readers' pages, «Para ti» and the widget
	 *
	 * @param int $id The Edition's id
	 * @return DataResponse<Http::STATUS_OK, array{edition: IaEdition}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: Withdrawn
	 * 403: The caller isn't one of its Bulletin's Editors
	 * 404: No such Edition, it isn't published yet, or the caller can't see it
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/editions/{id}/withdrawal')]
	public function withdrawEdition(int $id): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['edition' => $this->editions->withdraw($this->user(), $id)]), self::NO_EDITION);
	}

	/**
	 * Undo an Edition's withdrawal, as an Editor of its Bulletin: its Readers see it again
	 *
	 * @param int $id The Edition's id
	 * @return DataResponse<Http::STATUS_OK, array{edition: IaEdition}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: Back for its Readers
	 * 403: The caller isn't one of its Bulletin's Editors
	 * 404: No such Edition, it isn't published yet, or the caller can't see it
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/editions/{id}/withdrawal')]
	public function restoreEdition(int $id): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['edition' => $this->editions->restore($this->user(), $id)]), self::NO_EDITION);
	}

	/**
	 * The part of «Documentos» for Editors: the documents the caller's Editor groups watch (their
	 * Bulletins' Sources and their Automatic actions' folders) that the caller can open, each with its
	 * Reading and latest Review
	 *
	 * @param 'all'|'changed'|'expiring'|'findings' $filter Which: all, changed in the last week, expiring within 30 days or undated, or with findings
	 * @return DataResponse<Http::STATUS_OK, IaDocuments, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The documents the filter keeps, by name, and how many each filter keeps
	 * 403: The caller is no Editor
	 * 422: No such filter
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/documents')]
	public function documents(string $filter = 'all'): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse($this->documents->all($this->user(), $filter)));
	}

	/**
	 * One watched document: its row, its Reading's summary, and the Bulletins it appears in
	 *
	 * @param int $fileId The document's file id
	 * @return DataResponse<Http::STATUS_OK, array{document: IaDocument}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: The document
	 * 403: The caller is no Editor
	 * 404: Not a document the caller's groups watch, or one they can't open
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/documents/{fileId}')]
	public function document(int $fileId): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['document' => $this->documents->one($this->user(), $fileId)]), self::NO_DOCUMENT);
	}

	/**
	 * The documents of the team folders that the caller can open, each with its type, its team and its date, and how many
	 * there are: those that the filters leave, in parts of 50, the newest first
	 *
	 * The filters go in the body, so that no access log holds the name. `ofAnyType` are all that the filters other than the
	 * type leave. `leftOut` are the folders «IA» doesn't read by itself among all that the caller can open now, whatever the filters.
	 *
	 * @param 'acta'|'protocolo'|'instructivo'|'informe'|'resolucion'|'otro'|null $type The type; without it, any
	 * @param ?int $team The id of the team's folder; without it, any
	 * @param ?int $year The year of the date; without it, any
	 * @param string $name Words that are all in the document's name, whole or in part, whatever their capitals and accents; '' for any name
	 * @param int $offset How many documents to leave out before the first one given
	 * @param ?list<int> $folders The ids of the team folders to list alone; without it, all of the caller's. One that isn't among them leaves nothing
	 * @return DataResponse<Http::STATUS_OK, IaDocumentList, array{}>|DataResponse<Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_SERVICE_UNAVAILABLE, array{message: string}, array{}>
	 *
	 * 200: A part of the documents, how many there are in all, and how many of each type, team and year the other filters leave
	 * 422: No such type
	 * 503: The suite's search doesn't answer, or no document was read yet
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/document-list')]
	public function documentList(?string $type = null, ?int $team = null, ?int $year = null, #[\SensitiveParameter] string $name = '', int $offset = 0, ?array $folders = null): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse($this->documentList->part($this->user(), $type, $team, $year, $name, $offset, self::ids($folders))));
	}

	/**
	 * The documents that the same filters leave of the caller's list, all of them in its order, as an Excel file: the name, the type, the team, the folder and the date of each
	 *
	 * @param 'acta'|'protocolo'|'instructivo'|'informe'|'resolucion'|'otro'|null $type The type; without it, any
	 * @param ?int $team The id of the team's folder; without it, any
	 * @param ?int $year The year of the date; without it, any
	 * @param string $name Words that are all in the document's name, whole or in part, whatever their capitals and accents; '' for any name
	 * @param ?list<int> $folders The ids of the team folders to list alone; without it, all of the caller's. One that isn't among them leaves nothing
	 * @return DataDownloadResponse<Http::STATUS_OK, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', array{}>|DataResponse<Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_SERVICE_UNAVAILABLE, array{message: string}, array{}>
	 *
	 * 200: The file
	 * 422: No such type
	 * 503: The suite's search doesn't answer, or no document was read yet
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/document-list/file')]
	public function documentListFile(?string $type = null, ?int $team = null, ?int $year = null, #[\SensitiveParameter] string $name = '', ?array $folders = null): DataDownloadResponse|DataResponse {
		return $this->refusable(fn (): DataDownloadResponse => new DataDownloadResponse($this->documentList->file($this->user(), $type, $team, $year, $name, self::ids($folders)), DocumentListFile::NAME, DocumentListFile::MEDIA_TYPE));
	}

	/**
	 * Correct the type of a document of the caller's list: it holds for everybody, through the file's changes and renames, until somebody corrects it again or takes the correction back
	 *
	 * @param int $fileId The document's file id
	 * @param 'acta'|'protocolo'|'instructivo'|'informe'|'resolucion'|'otro'|null $type The type; null for the one that the rules say
	 * @return DataResponse<Http::STATUS_OK, array{before: 'acta'|'protocolo'|'instructivo'|'informe'|'resolucion'|'otro'|null}, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_SERVICE_UNAVAILABLE, array{message: string}, array{}>
	 *
	 * 200: Corrected; the type it had been corrected to until now, null for none
	 * 404: Not a document of the caller's list now: there is none, they can't open it, or «IA» doesn't read it by itself
	 * 422: No such type
	 * 503: The suite's search doesn't answer, or no document was read yet
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/admin/document-list/{fileId}')]
	public function correctType(int $fileId, ?string $type): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['before' => $this->documentList->correct($this->user(), $fileId, $type)]), self::NOT_FOUND);
	}

	/**
	 * «Acciones automáticas»: the Automatic actions of the caller's Editor groups, and the admin's
	 * Flow rules «Revisar con IA», read-only
	 *
	 * @return DataResponse<Http::STATUS_OK, array{actions: list<IaAction>, flowRules: list<IaFlowRule>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The actions and the Flow rules, by name
	 * 403: The caller is no Editor
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/actions')]
	public function actions(): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['actions' => $this->actions->all($this->user()), 'flowRules' => $this->flowRules->all()]));
	}

	/**
	 * Put an Automatic action on a folder: every file added to it, changed in it, moved or copied into it is reviewed in Off hours
	 *
	 * @param string $name The action's name
	 * @param string $editorGroup The caller's Editor group that owns it
	 * @param string $folder The folder's file id: one the whole Editor group can open
	 * @param string $instructions What the Reviews should also check, up to 1000 characters; '' for none
	 * @return DataResponse<Http::STATUS_CREATED, array{action: IaAction}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The action
	 * 403: The caller isn't in that Editor group
	 * 422: A field isn't one, the folder is in the «Recursos Humanos» folder or a protected one, or a member of the Editor group can't open it
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/actions')]
	public function createAction(string $name, string $editorGroup, string $folder, string $instructions = ''): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse([
			'action' => $this->actions->create($this->user(), ['name' => $name, 'editorGroup' => $editorGroup, 'folder' => $folder, 'instructions' => $instructions]),
		], Http::STATUS_CREATED), self::NO_ACTION);
	}

	/**
	 * Change an Automatic action of the caller's Editor group: its name, folder and instructions
	 *
	 * @param int $id The action's id
	 * @param string $name The action's name
	 * @param string $folder The folder's file id: one the whole Editor group can open
	 * @param string $instructions What the Reviews should also check, up to 1000 characters; '' for none
	 * @return DataResponse<Http::STATUS_OK, array{action: IaAction}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The action, changed
	 * 403: The caller isn't in its Editor group
	 * 404: No such action
	 * 422: A field isn't one, the folder is in the «Recursos Humanos» folder or a protected one, or a member of the Editor group can't open it
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/actions/{id}')]
	public function changeAction(int $id, string $name, string $folder, string $instructions = ''): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse([
			'action' => $this->actions->change($this->user(), $id, ['name' => $name, 'folder' => $folder, 'instructions' => $instructions]),
		]), self::NO_ACTION);
	}

	/**
	 * Delete an Automatic action of the caller's Editor group: no new Review comes from it; its reports stay
	 *
	 * @param int $id The action's id
	 * @return DataResponse<Http::STATUS_OK, array{}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: Deleted
	 * 403: The caller isn't in its Editor group
	 * 404: No such action
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/actions/{id}')]
	public function deleteAction(int $id): DataResponse {
		return $this->refusable(function () use ($id): DataResponse {
			$this->actions->delete($this->user(), $id);
			return new DataResponse([]);
		}, self::NO_ACTION);
	}

	/**
	 * The caller's calendars, theirs and those shared with them, to pick a Bulletin's Sources from
	 *
	 * @return DataResponse<Http::STATUS_OK, array{calendars: list<array{id: string, name: string}>}, array{}>
	 *
	 * 200: The calendars
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/calendars')]
	public function calendars(): DataResponse {
		$calendars = array_map(static fn ($calendar): array => ['id' => $calendar->getKey(), 'name' => Access::calendarName($calendar)],
			$this->access->calendarsOf($this->user()));
		return new DataResponse(['calendars' => $calendars]);
	}

	/**
	 * The groups whose name or id holds the search, for an Editor picking a Bulletin's Readers
	 *
	 * @param string $search What the Editor typed
	 * @return DataResponse<Http::STATUS_OK, array{groups: list<IaGroup>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Up to 20 groups
	 * 403: The caller is no Editor
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/groups')]
	public function groups(string $search = ''): DataResponse {
		if ($this->access->editorGroups($this->user()) === []) {
			return new DataResponse(['message' => 'Solo los editores eligen lectores.'], Http::STATUS_FORBIDDEN);
		}
		return new DataResponse(['groups' => $this->found($search)]);
	}

	/**
	 * The caller's Meetings, newest first, without their Pieces
	 *
	 * @return DataResponse<Http::STATUS_OK, array{meetings: list<IaEscribaMeetingItem>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The Meetings; none for anyone who never recorded one
	 * 403: «Escriba Virtual» is off for the caller
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/meetings')]
	public function meetings(): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['meetings' => $this->meetings->mine($this->user())]), self::NO_MEETING);
	}

	/**
	 * Start recording a Meeting, as its Secretario de actas
	 *
	 * @param string $title The Meeting's title, up to 200 characters
	 * @param int $folder The file id of its Destination, the folder whose «Actas» folder its Acta goes to: one the caller can open
	 * @param bool $consent Whether the caller told the people present that the Meeting is recorded: it must be true
	 * @param string $place Where the Meeting is held, up to 200 characters; the Acta copies it as «Lugar»
	 * @param string $presides Who presides, as «Nombre — Cargo», up to 200 characters
	 * @param string $attendees The Asistentes, one per line as «Nombre — Cargo», up to 4000 characters
	 * @param string $excused Those who sent apologies («Se excusan»), one per line, up to 4000 characters
	 * @param string $tabla The Tabla, one topic per line, up to 4000 characters; empty, the Model writes it from what was said
	 * @return DataResponse<Http::STATUS_CREATED, array{meeting: IaEscribaMeeting}, array{}>|DataResponse<Http::STATUS_CONFLICT, array{message: string, meeting: int}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The Meeting, recording
	 * 403: «Escriba Virtual» is off for the caller
	 * 409: The caller is recording another Meeting or has it paused: its id, to go back to it
	 * 422: No consent, no title or one over 200 characters, a folder the caller can't open or in the «Recursos Humanos» folder, a typed field over its limit, or under 1 GiB free on the Recordings' disk
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/meetings')]
	public function startMeeting(string $title, int $folder, bool $consent, string $place = '', string $presides = '', string $attendees = '', string $excused = '', string $tabla = ''): DataResponse {
		return $this->refusable(fn (): DataResponse => $this->stillRecording(fn (): DataResponse => new DataResponse(['meeting' => $this->meetings->start($this->user(), $title, $folder, $consent, $place, $presides, $attendees, $excused, $tabla)], Http::STATUS_CREATED)), self::NO_MEETING);
	}

	/**
	 * One of the caller's Meetings, with the Pieces after a sequence number and the text of each one transcribed
	 *
	 * @param int $id The Meeting's id
	 * @param int $since The sequence number of the last Piece the caller has; -1 for all of them
	 * @return DataResponse<Http::STATUS_OK, array{meeting: IaEscribaMeeting}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: The Meeting
	 * 403: «Escriba Virtual» is off for the caller
	 * 404: No such Meeting of the caller's
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/meetings/{id}')]
	public function meeting(int $id, int $since = -1): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['meeting' => $this->meetings->one($this->user(), $id, $since)]), self::NO_MEETING);
	}

	/**
	 * What one of the caller's Meetings carries over as the Acta anterior of a new one
	 *
	 * Its typed title, place, who presides and Asistentes, its Destination while the caller can
	 * open it, and the items its Acta file offers for the Tabla now: each Pendiente under
	 * «PENDIENTES» and each row of «ACUERDOS Y COMPROMISOS».
	 *
	 * @param int $id The Meeting's id
	 * @return DataResponse<Http::STATUS_OK, array{carryOver: IaCarryOver}, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The Carry-over; a heading the Acta file no longer has offers nothing and is named in a notice
	 * 404: No such Meeting of the caller's
	 * 422: The Meeting has no Acta file the caller can open, its file can't be read, or it is in the «Recursos Humanos» folder
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/meetings/{id}/carry-over')]
	public function carryOver(int $id): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['carryOver' => $this->meetings->carryOver($this->user(), $id)]), self::NO_MEETING);
	}

	/**
	 * Pause one of the caller's Meetings: its browser captures nothing until it is resumed, and the paused time is left out of its Recording
	 *
	 * @param int $id The Meeting's id
	 * @return DataResponse<Http::STATUS_OK, array{meeting: IaEscribaMeeting}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The Meeting, paused
	 * 403: «Escriba Virtual» is off for the caller
	 * 404: No such Meeting of the caller's
	 * 422: The Meeting is not recording
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/meetings/{id}/pause')]
	public function pauseMeeting(int $id): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['meeting' => $this->meetings->pause($this->user(), $id)]), self::NO_MEETING);
	}

	/**
	 * Resume one of the caller's paused Meetings
	 *
	 * @param int $id The Meeting's id
	 * @return DataResponse<Http::STATUS_OK, array{meeting: IaEscribaMeeting}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The Meeting, recording
	 * 403: «Escriba Virtual» is off for the caller
	 * 404: No such Meeting of the caller's
	 * 422: The Meeting is not paused
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/meetings/{id}/resume')]
	public function resumeMeeting(int $id): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['meeting' => $this->meetings->resume($this->user(), $id)]), self::NO_MEETING);
	}

	/**
	 * «Silenciar»: one of the caller's recording Meetings sends no sound from now on; its clock runs and its muted time counts toward the 3 hours
	 *
	 * @param int $id The Meeting's id
	 * @param int $offset Milliseconds of the Meeting's recording time at which the page muted it
	 * @return DataResponse<Http::STATUS_OK, array{meeting: IaEscribaMeeting}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The Meeting, with its muted stretches
	 * 403: «Escriba Virtual» is off for the caller
	 * 404: No such Meeting of the caller's
	 * 422: The Meeting is not recording, is muted already, or the offset is out of bounds
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/meetings/{id}/mute')]
	public function muteMeeting(int $id, int $offset): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['meeting' => $this->meetings->mute($this->user(), $id, $offset)]), self::NO_MEETING);
	}

	/**
	 * «Activar sonido»: one of the caller's muted Meetings sounds again
	 *
	 * @param int $id The Meeting's id
	 * @param int $offset Milliseconds of the Meeting's recording time at which the page sounded again
	 * @return DataResponse<Http::STATUS_OK, array{meeting: IaEscribaMeeting}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The Meeting, with its muted stretches
	 * 403: «Escriba Virtual» is off for the caller
	 * 404: No such Meeting of the caller's
	 * 422: The Meeting is not muted, or the offset is before its mute or past 3 hours
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/meetings/{id}/unmute')]
	public function unmuteMeeting(int $id, int $offset): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['meeting' => $this->meetings->unmute($this->user(), $id, $offset)]), self::NO_MEETING);
	}

	/**
	 * End one of the caller's Meetings: it stops recording, its Pieces are transcribed, and its Acta is written into its Destination's «Actas» folder once every Piece is settled
	 *
	 * @param int $id The Meeting's id
	 * @return DataResponse<Http::STATUS_OK, array{meeting: IaEscribaMeeting}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * An Interrumpida Meeting («Terminar y escribir el acta») ends when its recording page last answered.
	 *
	 * 200: The Meeting: transcribing, writing its Acta, or ready
	 * 403: «Escriba Virtual» is off for the caller
	 * 404: No such Meeting of the caller's
	 * 422: The Meeting has already ended
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/meetings/{id}/end')]
	public function endMeeting(int $id): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['meeting' => $this->meetings->end($this->user(), $id)]), self::NO_MEETING);
	}

	/**
	 * The heartbeat of the page recording one of the caller's Meetings: a recording or paused Meeting whose page sends none for 2 minutes becomes Interrumpida
	 *
	 * @param int $id The Meeting's id
	 * @return DataResponse<Http::STATUS_OK, array{meeting: IaEscribaMeetingItem}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The Meeting, without its Pieces
	 * 403: «Escriba Virtual» is off for the caller
	 * 404: No such Meeting of the caller's
	 * 422: The Meeting is neither recording nor paused
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/meetings/{id}/heartbeat')]
	public function meetingHeartbeat(int $id): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['meeting' => $this->meetings->heartbeat($this->user(), $id)]), self::NO_MEETING);
	}

	/**
	 * «Continuar grabación»: one of the caller's Interrumpida Meetings records again, its next Piece after its last one
	 *
	 * @param int $id The Meeting's id
	 * @return DataResponse<Http::STATUS_OK, array{meeting: IaEscribaMeeting}, array{}>|DataResponse<Http::STATUS_CONFLICT, array{message: string, meeting: int}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The Meeting, recording, with all its Pieces
	 * 403: «Escriba Virtual» is off for the caller
	 * 404: No such Meeting of the caller's
	 * 409: The caller is recording another Meeting or has it paused: its id, to go back to it
	 * 422: The Meeting is not Interrumpida
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/meetings/{id}/continue')]
	public function continueMeeting(int $id): DataResponse {
		return $this->refusable(fn (): DataResponse => $this->stillRecording(fn (): DataResponse => new DataResponse(['meeting' => $this->meetings->continueRecording($this->user(), $id)])), self::NO_MEETING);
	}

	/**
	 * «Rehacer acta»: the Model writes the Acta of one of the caller's Meetings again from its kept Transcript, into a new file beside the last one, which stays as it is
	 *
	 * @param int $id The Meeting's id
	 * @return DataResponse<Http::STATUS_OK, array{meeting: IaEscribaMeeting}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The Meeting, its Acta being written again
	 * 403: «Escriba Virtual» is off for the caller
	 * 404: No such Meeting of the caller's
	 * 422: The Meeting's Acta is not ready, or is Finalizada
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/meetings/{id}/redo')]
	public function redoActa(int $id): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['meeting' => $this->meetings->redo($this->user(), $id)]), self::NO_MEETING);
	}

	/**
	 * «Finalizar»: the Recording and Transcript of one of the caller's Meetings are deleted, and its Acta is Finalizada; its Acta files stay
	 *
	 * @param int $id The Meeting's id
	 * @return DataResponse<Http::STATUS_OK, array{meeting: IaEscribaMeeting}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The Meeting, Finalizada
	 * 403: «Escriba Virtual» is off for the caller
	 * 404: No such Meeting of the caller's
	 * 422: The Meeting's Acta is not ready, or is Finalizada already
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/meetings/{id}/finalize')]
	public function finalizeMeeting(int $id): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['meeting' => $this->meetings->finalize($this->user(), $id)]), self::NO_MEETING);
	}

	/**
	 * The WAV audio of a Piece of one of the caller's Meetings, as it was uploaded, to listen to
	 *
	 * @param int $id The Meeting's id
	 * @param int $sequence The Piece's sequence number
	 * @return DataDownloadResponse<Http::STATUS_OK, 'audio/wav', array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: The Piece's audio
	 * 403: «Escriba Virtual» is off for the caller
	 * 404: No such Meeting of the caller's, or no such Piece of it: one of a Finalizada Meeting is gone
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/meetings/{id}/pieces/{sequence}')]
	public function pieceAudio(int $id, int $sequence): DataDownloadResponse|DataResponse {
		return $this->refusable(fn (): DataDownloadResponse => new DataDownloadResponse($this->meetings->audio($this->user(), $id, $sequence), "$sequence.wav", 'audio/wav'), self::NO_MEETING);
	}

	/**
	 * Upload a Piece of one of the caller's Meetings: its WAV audio is the request's body
	 *
	 * The Speech model transcribes it; the Meeting shows its text once it is ready. Uploading the
	 * same sequence number again answers the Piece already there, unchanged.
	 *
	 * @param int $id The Meeting's id
	 * @param int $sequence The Piece's sequence number, from 0
	 * @param int $offset Where the Piece starts in recording time, in milliseconds
	 * @param int $duration How long the Piece lasts, in milliseconds: more than 0 and up to 30 000
	 * @return DataResponse<Http::STATUS_CREATED|Http::STATUS_OK, array{piece: IaPiece}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_SERVICE_UNAVAILABLE, array{message: string}, array{}>
	 *
	 * 201: The Piece, being transcribed
	 * 200: The Piece already uploaded with this sequence number
	 * 403: «Escriba Virtual» is off for the caller
	 * 404: No such Meeting of the caller's
	 * 422: A number out of bounds, a Piece that ends past 3 hours of recording, or a body that is no WAV or is over 2 MiB
	 * 503: No provider takes the Speech model's tasks now: the same Piece may be uploaded again later
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::PIECE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/meetings/{id}/pieces/{sequence}')]
	public function uploadPiece(int $id, int $sequence, int $offset, int $duration): DataResponse {
		return $this->refusable(function () use ($id, $sequence, $offset, $duration): DataResponse {
			// A body that is neither a form nor JSON comes as a stream, one byte past the limit at most.
			$body = $this->request->put;
			$audio = is_resource($body) ? (string)stream_get_contents($body, Meetings::MAX_BYTES + 1) : '';
			['created' => $created, 'piece' => $piece] = $this->meetings->upload($this->user(), $id, $sequence, $offset, $duration, $audio);
			return new DataResponse(['piece' => $piece], $created ? Http::STATUS_CREATED : Http::STATUS_OK);
		}, self::NO_MEETING);
	}

	/**
	 * The Destinations whose folder the caller can open, in the order they were added
	 *
	 * @return DataResponse<Http::STATUS_OK, array{destinations: list<IaDestination>, canAdd: bool}, array{}>
	 *
	 * 200: The Destinations, each with whether the caller can create files in its folder, its kind and whether the caller manages it, and whether the caller may add one
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/destinations')]
	public function destinations(): DataResponse {
		return new DataResponse(['destinations' => $this->destinations->visible($this->user()), 'canAdd' => $this->destinations->canAdd($this->user())]);
	}

	/**
	 * Make a folder a Destination, for everyone who can open it: named after the folder, or inside a team's folder «<team> · <subfolder>»
	 *
	 * @param int $folder The folder's file id: one the caller can create files in
	 * @return DataResponse<Http::STATUS_CREATED|Http::STATUS_OK, array{destination: IaDestination}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The Destination
	 * 200: The Destination the folder already is
	 * 403: The caller does not manage the team whose folder holds it, or every Destination for a folder in none
	 * 422: A folder the caller can't open or create files in, or one in the «Recursos Humanos» folder
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/destinations')]
	public function addDestination(int $folder): DataResponse {
		return $this->refusable(function () use ($folder): DataResponse {
			['created' => $created, 'destination' => $destination] = $this->destinations->add($this->user(), $folder);
			return new DataResponse(['destination' => $destination], $created ? Http::STATUS_CREATED : Http::STATUS_OK);
		}, self::NO_DESTINATION);
	}

	/**
	 * Rename a Destination
	 *
	 * @param int $id The Destination's id
	 * @param string $name Its new name, 1 to 255 characters
	 * @return DataResponse<Http::STATUS_OK, array{destination: IaDestination}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The Destination
	 * 403: The caller does not manage it
	 * 404: No such Destination, or its folder is one the caller can't open
	 * 422: A name of no characters or more than 255
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/destinations/{id}')]
	public function renameDestination(int $id, string $name): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['destination' => $this->destinations->rename($this->user(), $id, $name)]), self::NO_DESTINATION);
	}

	/**
	 * Remove a Destination: the Actas in its folder stay
	 *
	 * @param int $id The Destination's id
	 * @return DataResponse<Http::STATUS_OK, array{destinations: list<IaDestination>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: The Destinations left that the caller can open
	 * 403: The caller does not manage it
	 * 404: No such Destination, or its folder is one the caller can't open
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/destinations/{id}')]
	public function removeDestination(int $id): DataResponse {
		return $this->refusable(fn (): DataResponse => new DataResponse(['destinations' => $this->destinations->remove($this->user(), $id)]), self::NO_DESTINATION);
	}

	/**
	 * «Buscar en documentos»: the passages of the documents the caller can open that answer a question, best first
	 *
	 * At most 6. The question goes in the body, so that no access log holds it. It is kept for the caller alone with its
	 * sources' files and places, never their text, and the Model is asked for its answer, which GET questions/{id} gives.
	 *
	 * A follow-up is searched with its own words and those of the question that opened its topic; `searched` says them. It
	 * is searched in its topic's team folders too, and `folders` given with it are not looked at.
	 *
	 * One that asks how many documents of a type there are, and at most of which team and year, is not searched: `count` has
	 * the number of them in the caller's Document list, in the same folders, and there is no passage and no answer.
	 *
	 * `wordsOnly` says whether it was searched by its words alone, as no embedding model answered in time or the server has
	 * none. Only this answer has it: it is not kept.
	 *
	 * @param string $question The question, in the caller's words, up to 1000 characters
	 * @param ?int $topic The id of the caller's question that opened the topic this one follows; null opens another
	 * @param ?list<int> $folders The ids of the team folders to look in, of those GET search/folders gives; null for all that the caller can open
	 * @return DataResponse<Http::STATUS_OK, IaQuestion, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_SERVICE_UNAVAILABLE, array{message: string}, array{}>
	 *
	 * 200: The question with its passages, each with its text, its file as the caller sees it, the version read, its place in it, whether the file was read from a scan and the document's date (YYYY-MM-DD), which is its file's when its text says none
	 * 403: «Buscar en documentos» is off for the caller
	 * 404: The same for a topic of another person's, for a question that follows another and for one that doesn't exist; and the same for any folder that is not among those the caller can pick, whatever the reason, and for one that doesn't exist
	 * 422: The question is empty or too long
	 * 503: Elasticsearch doesn't answer, or no document was read yet
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::SEARCH_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/search')]
	public function search(#[\SensitiveParameter] string $question, ?int $topic = null, ?array $folders = null): DataResponse {
		// What isn't there is the topic given or, without one, a folder.
		return $this->searching(fn (): DataResponse => new DataResponse($this->answers->ask($this->user(), $question, $topic, self::ids($folders))), $topic === null ? self::NO_TEAM_FOLDER : self::NO_QUESTION);
	}

	/**
	 * The team folders the caller can pick for a question: those they can open and that «IA» uses, by path
	 *
	 * @return DataResponse<Http::STATUS_OK, array{folders: list<array{id: int, path: string}>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The folders; neither the protected ones nor the «Recursos Humanos» folder
	 * 403: «Buscar en documentos» is off for the caller
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/search/folders')]
	public function searchFolders(): DataResponse {
		return $this->searching(function (): DataResponse {
			$used = $this->teamFolders->split($this->user())['used'];
			return new DataResponse(['folders' => array_map(static fn (int $id, string $path): array => compact('id', 'path'), array_keys($used), $used)]);
		});
	}

	/**
	 * How many of the documents the caller can open wait for the night, each number up to 100
	 *
	 * `toPrepare` are those already read that get their vectors at night, as there are too many for the day: until then only
	 * their words find them. `toRead` are those not read yet: until then no question finds them. `more` says that there
	 * are more than `count`.
	 *
	 * @return DataResponse<Http::STATUS_OK, IaWaitingDocuments, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_SERVICE_UNAVAILABLE, array{message: string}, array{}>
	 *
	 * 200: The two numbers; they say nothing of a document that the caller can't open
	 * 403: «Buscar en documentos» is off for the caller
	 * 503: Elasticsearch doesn't answer
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/search/waiting')]
	public function searchWaiting(): DataResponse {
		return $this->searching(fn (): DataResponse => new DataResponse($this->search->waiting($this->user())));
	}

	/**
	 * A question the caller asked, its sources checked again: the first six they can still open and each other one its answer cites, and that answer while they can open all that the Model read
	 *
	 * The answer's state: none (no source, so none is written), waiting (with how many go before it, null when that is not
	 * known), working, done (with no statements when the sources don't answer the question), failed, or gone (a source
	 * changed or can no longer be opened, or the section was turned off for the caller while the answer was in line).
	 *
	 * `count` is null unless the question asks how many documents there are: then it is counted again, as the caller's
	 * Document list is now. `team` is the one asked for, without its name once the caller can't open its folder or «IA»
	 * doesn't use it; `teams` are those with any, the most first; `folders` are the ids behind the question's own.
	 *
	 * A done answer has a note when an older passage says otherwise than the newest one it cites, and only then those of the two
	 * documents have an age.
	 *
	 * `folders` are the paths of its topic's team folders that the caller can still pick, or null when it was asked of all
	 * that is theirs. `leftOut` are those of the folders «IA» doesn't read by itself among all that the caller can open now,
	 * the same for every question: they say nothing of where an answer is. How it was searched is not kept, so there is no
	 * `wordsOnly`.
	 *
	 * @param int $id The question's id
	 * @return DataResponse<Http::STATUS_OK, IaQuestion, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_SERVICE_UNAVAILABLE, array{message: string}, array{}>
	 *
	 * 200: The question; each statement of its answer, and its note, names its passages by their place in the list, from 1
	 * 403: «Buscar en documentos» is off for the caller
	 * 404: The same for another person's question, an administrator asking or not, and for one that doesn't exist
	 * 503: Elasticsearch doesn't answer, or no document was read yet
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/questions/{id}')]
	public function question(int $id): DataResponse {
		return $this->searching(fn (): DataResponse => new DataResponse($this->answers->one($this->user(), $id)), self::NO_QUESTION);
	}

	/**
	 * «Leer aquí»: a passage and the text around it, as long as the caller can open its file and it has not changed
	 *
	 * @param int $fileId The file's id
	 * @param int $position The passage's position in it
	 * @param string $etag The version of the file the passage was read from
	 * @return DataResponse<Http::STATUS_OK, IaPassageText, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_SERVICE_UNAVAILABLE, array{message: string}, array{}>
	 *
	 * 200: The passage, with the text before and after it
	 * 403: «Buscar en documentos» is off for the caller
	 * 404: The same for a file the caller can't open, one that changed and one that doesn't exist
	 * 503: Elasticsearch doesn't answer, or no document was read yet
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/passages/{fileId}/{position}')]
	public function passageText(int $fileId, int $position, string $etag): DataResponse {
		return $this->searching(fn (): DataResponse => new DataResponse($this->search->around($this->user(), $fileId, $position, $etag)), self::NO_PASSAGE);
	}

	/**
	 * «Tus preguntas»: the caller's topics, the last asked first
	 *
	 * A topic has the id and the text of the question that opened it, how many follow it, and when the last one was asked
	 * (a Unix time), from which its 90 days count.
	 *
	 * @return DataResponse<Http::STATUS_OK, array{topics: list<IaTopic>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The caller's topics, nobody else's
	 * 403: «Buscar en documentos» is off for the caller
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/topics')]
	public function topics(): DataResponse {
		return $this->searching(fn (): DataResponse => new DataResponse(['topics' => $this->answers->topics($this->user())]));
	}

	/**
	 * The questions of one of the caller's topics in the order asked, each as GET questions/{id} gives it
	 *
	 * @param int $id The id of the question that opened it
	 * @return DataResponse<Http::STATUS_OK, array{questions: list<IaQuestion>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_SERVICE_UNAVAILABLE, array{message: string}, array{}>
	 *
	 * 200: Its questions
	 * 403: «Buscar en documentos» is off for the caller
	 * 404: The same for another person's topic, an administrator asking or not, for one the caller erased, for a question that follows another and for one that doesn't exist
	 * 503: Elasticsearch doesn't answer, or no document was read yet
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/topics/{id}')]
	public function topic(int $id): DataResponse {
		return $this->searching(fn (): DataResponse => new DataResponse(['questions' => $this->answers->topic($this->user(), $id)]));
	}

	/**
	 * «Borrar»: erases one of the caller's topics, which is gone at once and can come back for a minute (POST topics/restore)
	 *
	 * @param int $id The id of the question that opened it
	 * @return DataResponse<Http::STATUS_OK, array{erased: list<int>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: The topic erased
	 * 403: «Buscar en documentos» is off for the caller
	 * 404: As GET topics/{id}
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/topics/{id}')]
	public function eraseTopic(int $id): DataResponse {
		return $this->searching(fn (): DataResponse => new DataResponse(['erased' => $this->answers->erase($this->user(), $id)]));
	}

	/**
	 * «Borrar todas»: erases all of the caller's topics, as DELETE topics/{id} does one
	 *
	 * @return DataResponse<Http::STATUS_OK, array{erased: list<int>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The topics erased, none when there were none
	 * 403: «Buscar en documentos» is off for the caller
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/topics')]
	public function eraseTopics(): DataResponse {
		return $this->searching(fn (): DataResponse => new DataResponse(['erased' => $this->answers->erase($this->user())]));
	}

	/**
	 * «Deshacer»: brings back topics the caller erased less than a minute ago
	 *
	 * @param list<int> $topics The topics, as erasing them answered
	 * @return DataResponse<Http::STATUS_OK, array{}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: Those that could come back are back
	 * 403: «Buscar en documentos» is off for the caller
	 * 404: None could: their minute is over, or they are another person's
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/topics/restore')]
	public function restoreTopics(array $topics): DataResponse {
		return $this->searching(function () use ($topics): DataResponse {
			$this->answers->restore($this->user(), array_map(intval(...), array_values($topics)));
			return new DataResponse([]);
		});
	}

	/** @return list<IaGroup> up to GROUPS_SHOWN groups whose name or id holds $search */
	private function found(string $search): array {
		return $this->named(array_values(array_map(static fn ($group): string => $group->getGID(), $this->groups->search($search, self::GROUPS_SHOWN))));
	}

	/**
	 * $answer's response, or the Spanish reason it was refused: 403, 404 ($notFound), 422 or 503.
	 *
	 * @template T of Response
	 * @param callable(): T $answer
	 * @return T|DataResponse
	 */
	private function refusable(callable $answer, string $notFound = self::NO_BULLETIN): Response {
		try {
			return $answer();
		} catch (Forbidden $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => $notFound], Http::STATUS_NOT_FOUND);
		} catch (Refused $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (Unavailable $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_SERVICE_UNAVAILABLE);
		}
	}

	/**
	 * refusable() for the routes of «Buscar en documentos», every one of them (MetadataTest): 403 while it is off for the caller.
	 *
	 * @param callable(): DataResponse $answer
	 */
	private function searching(callable $answer, string $notFound = self::NO_QUESTION): DataResponse {
		return $this->refusable(fn (): DataResponse => $this->access->search($this->user()) ? $answer() : throw new Forbidden(self::NO_SEARCH), $notFound);
	}

	/**
	 * $answer, or 409 with the Meeting its caller is recording or has paused, when that refuses it.
	 *
	 * @param callable(): DataResponse $answer
	 */
	private function stillRecording(callable $answer): DataResponse {
		try {
			return $answer();
		} catch (StillRecording $e) {
			return new DataResponse(['message' => $e->getMessage(), 'meeting' => $e->meeting->getId()], Http::STATUS_CONFLICT);
		}
	}

	/** Whether the caller changes who uses «IA»: Dirección, Subdirección and Nextcloud's admins do. */
	private function changesWhoUses(): bool {
		return $this->groups->isAdmin($this->user()) || $this->settings->isManager($this->user());
	}

	/**
	 * @param ?array<mixed> $folders as a request gives them
	 * @return ?list<int>
	 */
	private static function ids(?array $folders): ?array {
		return $folders === null ? null : array_map(intval(...), array_values($folders));
	}

	/** @return IaAdminSettings */
	private function adminView(): array {
		$users = $this->settings->iaGroups();
		return [
			'whoUses' => [
				'groups' => $users === null ? null : array_map(fn (array $group): array => $group + ['fixed' => $this->settings->isFixed($group['id'])], $this->named($users)),
				'allowed' => $this->changesWhoUses(),
			],
			'administrators' => $this->named($this->access->administrators()),
			'models' => $this->settings->models(),
			'modelSwitch' => $this->modelSwitch->view($this->groups->isAdmin($this->user())),
			'editorGroups' => $this->named($this->settings->editorGroups()),
			'offHours' => $this->settings->offHours(),
			'timezone' => $this->settings->timezone(),
			'escriba' => [
				'enabled' => $this->settings->escribaEnabled(),
				'groups' => $this->named($this->settings->escribaGroups()),
				'letterhead' => $this->actaFile->letterhead(),
				'opensTheming' => $this->access->opensAdministration($this->user(), 'theming'),
			],
		];
	}

	/** @return IaSearchSettings */
	private function searchView(): array {
		return ['enabled' => $this->settings->searchEnabled(), 'groups' => $this->named($this->settings->searchGroups()), 'documents' => $this->section->documents()];
	}

	/**
	 * @param list<string> $ids groups; one deleted since is named by its id
	 * @return list<IaGroup>
	 */
	private function named(array $ids): array {
		return array_map(fn (string $id): array => ['id' => $id, 'name' => $this->groups->get($id)?->getDisplayName() ?? $id], $ids);
	}

	/** The signed-in caller, whom #[NoAdminRequired] guarantees. */
	private function user(): string {
		return (string)$this->session->getUser()?->getUID();
	}
}
