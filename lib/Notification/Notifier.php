<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Notification;

use OCA\Ia\Access\Access;
use OCA\Ia\AppInfo\Application;
use OCA\Ia\Model\Health;
use OCP\IURLGenerator;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * «IA»'s notifications, in Spanish: «Revisión lista» to whoever asked for it, «Nueva edición» to a
 * Bulletin's Readers, «Edición atrasada» and a Source that can't be read or is gone to its Editors,
 * an Edition that could not be written, and why, to its Editors and the admins,
 * «El acta está lista» to a Meeting's Secretario de actas, with a link to the Acta's file, or that it
 * could not be saved, with a link to the Meeting; and to the admins, with a link to «Estado», that
 * the Model or the Speech model has been down for Health::ALERT or that the Recordings' disk has
 * less than Health::LOW_FREE free, and, with a link to «General», that the Model in use left the
 * suite's Model list.
 *
 * None shows, is pushed or is mailed to someone while they don't use «IA» (Access::uses, ADR 0009).
 */
class Notifier implements INotifier {
	public function __construct(
		private IURLGenerator $url,
		private Access $access,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return 'IA';
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		// Unknown leaves it out and keeps it, for when they use «IA» again; AlreadyProcessedException would erase it.
		if ($notification->getApp() !== Application::APP_ID || !$this->access->uses($notification->getUser())) {
			throw new UnknownNotificationException();
		}
		$id = $notification->getObjectId();
		$parameters = $notification->getSubjectParameters();
		$app = $this->url->linkToRouteAbsolute('ia.page.index');
		$bulletin = $app . '#boletines/' . (int)($parameters['bulletin'] ?? 0);
		$admin = "$app#configuracion/estado";
		[$subject, $link] = match ($notification->getSubject()) {
			'review_ready' => ['Revisión lista: {name}', "$app#revisiones/$id"],
			'edition_published' => ['Nueva edición: {name}', "$bulletin/$id"],
			'edition_late' => ['Edición atrasada: {name}', $bulletin],
			'edition_failed' => ['No se pudo escribir la edición de {name}: {reason}', isset($parameters['estado']) ? $admin : $bulletin],
			'source_unreadable' => ['No se pudo leer {source}, fuente de {name}', $bulletin],
			'source_gone' => ['Una fuente de {name} ya no está', $bulletin],
			'acta_ready' => ['El acta está lista: {name}', $this->url->linkToRouteAbsolute('files.viewcontroller.showFile', ['fileid' => (int)($parameters['file'] ?? 0)])],
			'acta_failed' => ['No se pudo guardar el acta: {name}', "$app#escriba/$id"],
			'meeting_interrupted' => ['Tu reunión quedó interrumpida: {name}', "$app#escriba/$id"],
			'model_down' => ['El modelo de «IA» no responde desde hace ' . intdiv(Health::ALERT, 60) . ' minutos', $admin],
			'speech_down' => ['El modelo de voz de «IA» no responde desde hace ' . intdiv(Health::ALERT, 60) . ' minutos', $admin],
			'disk_low' => ['Quedan menos de ' . intdiv(Health::LOW_FREE, 1024 ** 3) . ' GB libres para las grabaciones de «Escriba Virtual»', $admin],
			'model_off_list' => ['El modelo que usa «IA» ya no está en la lista de modelos aprobados', "$app#configuracion"],
			default => throw new UnknownNotificationException(),
		};
		$rich = [];
		$parsed = $subject;
		foreach (['name', 'source', 'reason'] as $key) {
			if (str_contains($subject, '{' . $key . '}')) {
				$value = (string)($parameters[$key] ?? '');
				$rich[$key] = ['type' => 'highlight', 'id' => "$key-$id", 'name' => $value];
				$parsed = str_replace('{' . $key . '}', $key === 'source' ? "«{$value}»" : $value, $parsed);
			}
		}
		return $notification
			->setRichSubject($subject, $rich)
			->setParsedSubject($parsed)
			->setLink($link)
			->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app-dark.svg')));
	}
}
