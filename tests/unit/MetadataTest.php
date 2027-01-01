<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Unit;

use DOMDocument;
use OCA\Ia\Access\TeamFolders;
use OCA\Ia\Controller\ApiController;
use OCA\Ia\Controller\PageController;
use OCA\Ia\Search\DocumentList;
use OCA\Ia\Settings\Admin;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The repo says true things about itself, and this file fails when they stop being true
 * (Estadística's MetadataTest, which is farmacia's, cut to what «IA» promises so far).
 */
class MetadataTest extends TestCase {
	private const APP_DIR = __DIR__ . '/../..';

	private function infoXml(): DOMDocument {
		$doc = new DOMDocument();
		self::assertTrue($doc->load(self::APP_DIR . '/appinfo/info.xml'), 'appinfo/info.xml must parse');
		return $doc;
	}

	private function text(string $tag): string {
		$nodes = $this->infoXml()->getElementsByTagName($tag);
		self::assertGreaterThan(0, $nodes->length, "info.xml must carry <$tag>");
		return trim((string)$nodes->item(0)->textContent);
	}

	private function json(string $file): array {
		return json_decode((string)file_get_contents(self::APP_DIR . '/' . $file), true, 512, JSON_THROW_ON_ERROR);
	}

	/** @return list<ReflectionMethod> the public actions a class declares itself */
	private function actions(string $class): array {
		$actions = [];
		foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
			if ($method->getDeclaringClass()->getName() === $class && !str_starts_with($method->getName(), '__')) {
				$actions[] = $method;
			}
		}
		return $actions;
	}

	/** The release tag must be v + info.xml's version (pack-app), so every other copy agrees. */
	public function testEveryFileThatDeclaresAVersionDeclaresTheSameOne(): void {
		$version = $this->text('version');

		self::assertSame($version, $this->json('package.json')['version'], 'package.json declares a version info.xml does not');
		self::assertSame($version, $this->json('openapi.json')['info']['version'], 'openapi.json is generated: run make openapi');
	}

	public function testEveryDescriptionCarriesTheSummary(): void {
		$summary = $this->text('summary');

		self::assertSame($summary, $this->json('openapi.json')['info']['description'], 'openapi.json is generated: run make openapi');
		self::assertSame($summary, $this->json('package.json')['description']);
		self::assertSame($summary, $this->json('composer.json')['description']);
	}

	public function testTheDeclaredLicenceIsTheOneShipped(): void {
		self::assertSame('AGPL-3.0-or-later', $this->text('licence'));
		$text = (string)file_get_contents(self::APP_DIR . '/LICENSE');
		self::assertStringContainsString('GNU AFFERO GENERAL PUBLIC LICENSE', substr($text, 0, 200));
		self::assertGreaterThan(30_000, strlen($text), 'the AGPL text is long; a short file means the licence was not copied');
	}

	public function testEveryPhpFileUnderLibCarriesTheSpdxHeader(): void {
		$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::APP_DIR . '/lib', \FilesystemIterator::SKIP_DOTS));
		$checked = 0;
		foreach ($files as $file) {
			// lib/Vendor holds a vendored library under its own licence (scripts/vendor-pdfparser.sh).
			if ($file->getExtension() === 'php' && !str_starts_with($file->getPathname(), self::APP_DIR . '/lib/Vendor/')) {
				$checked++;
				self::assertStringContainsString('SPDX-License-Identifier: AGPL-3.0-or-later',
					(string)file_get_contents($file->getPathname(), length: 4096), "{$file->getPathname()} must carry the SPDX header");
			}
		}
		self::assertGreaterThan(0, $checked);
	}

	/**
	 * «IA» has one door, AccessMiddleware, which Nextcloud puts before every route of every controller here
	 * (APS-Conecta/ia#310). WhoUsesTest asks each route of ApiController and the page as someone without access: a
	 * route anywhere else fails here until that test asks it too.
	 */
	public function testEveryRouteIsOneThatWhoUsesTestAsks(): void {
		$controllers = array_map(static fn (string $path): string => basename($path, '.php'), glob(self::APP_DIR . '/lib/Controller/*.php'));
		self::assertSame(['ApiController', 'PageController'], $controllers);
		self::assertSame(['index'], array_map(static fn (ReflectionMethod $method): string => $method->getName(), $this->actions(PageController::class)));
		self::assertStringContainsString('$context->registerMiddleware(AccessMiddleware::class);', (string)file_get_contents(self::APP_DIR . '/lib/AppInfo/Application.php'));
	}

	/** Nextcloud's own check lets every signed-in person reach the page: AccessMiddleware says who opens it. */
	public function testThePageIsNotForNextcloudsAdminsAlone(): void {
		foreach ($this->actions(PageController::class) as $method) {
			self::assertCount(1, $method->getAttributes(NoAdminRequired::class),
				PageController::class . '::' . $method->getName() . ' must be #[NoAdminRequired]');
		}
	}

	/**
	 * Every OCS route is routed by its attribute and rate-limited, and is either open to every
	 * person who uses «IA», each action checking who may see what, or for those who
	 * administer «IA» alone, admins and the groups Settings\Admin is delegated to; never both. The Model switch is
	 * for Nextcloud's admins alone, so it carries neither (APS-Conecta/ia#134). An attribute deleted
	 * from one method is a route that is gone, admin-only or unbounded, silently (farmacia's gate).
	 */
	public function testEveryOcsRouteIsRoutedRateLimitedAndOpenOrDelegated(): void {
		$actions = $this->actions(ApiController::class);
		self::assertNotEmpty($actions);
		$adminOnly = [];

		foreach ($actions as $method) {
			$name = ApiController::class . '::' . $method->getName();
			self::assertCount(1, $method->getAttributes(ApiRoute::class), "$name must carry #[ApiRoute]");
			self::assertCount(1, $method->getAttributes(UserRateLimit::class), "$name must carry #[UserRateLimit]");
			$open = count($method->getAttributes(NoAdminRequired::class));
			$delegated = array_map(static fn ($attribute) => $attribute->getArguments()['settings'] ?? null, $method->getAttributes(AuthorizedAdminSetting::class));
			if ($open === 0 && $delegated === []) {
				$adminOnly[] = $method->getName();
				continue;
			}
			self::assertTrue($open === 1 xor $delegated === [Admin::class],
				"$name must be either #[NoAdminRequired] or #[AuthorizedAdminSetting(settings: Admin::class)]");
		}
		self::assertSame(['switchModel'], $adminOnly, "the routes for Nextcloud's admins alone");
	}

	/**
	 * «Buscar en documentos» has one door: each route for the staff that uses anything of OCA\Ia\Search, or TeamFolders,
	 * goes through ApiController::searching, which asks Access::search. A new one without it fails here (APS-Conecta/ia#220).
	 * The Document list is not of that section: it is for whoever uses «IA» (APS-Conecta/ia#321).
	 */
	public function testEveryRouteOfBuscarEnDocumentosGoesThroughItsDoor(): void {
		$services = [];
		foreach ((new ReflectionClass(ApiController::class))->getConstructor()->getParameters() as $parameter) {
			$type = (string)$parameter->getType();
			if ((str_starts_with($type, 'OCA\\Ia\\Search\\') && $type !== DocumentList::class) || $type === TeamFolders::class) {
				$services[] = $parameter->getName();
			}
		}
		$source = file(self::APP_DIR . '/lib/Controller/ApiController.php');
		$routes = [];
		foreach ($this->actions(ApiController::class) as $method) {
			$body = implode('', array_slice($source, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
			if ($method->getAttributes(NoAdminRequired::class) !== [] && preg_match('/\$this->(?:' . implode('|', $services) . ')\b/', $body) === 1) {
				$routes[] = $method->getName();
				self::assertStringContainsString('return $this->searching(', $body, "{$method->getName()} must go through searching()");
			}
		}
		// The routes whose refusal SearchSettingsTest reads: a new one goes there too.
		self::assertSame(['search', 'searchFolders', 'searchWaiting', 'question', 'passageText', 'topics', 'topic', 'eraseTopic', 'eraseTopics', 'restoreTopics'], $routes);
	}

	/**
	 * The vendored library ships its licence beside its code: the LGPL-3.0, the GPL-3.0 it
	 * supplements, and a NOTICE of the change made to it (scripts/vendor-pdfparser.sh).
	 */
	public function testEveryVendoredLibraryShipsItsLicence(): void {
		foreach (['LICENSE.txt', 'COPYING', 'NOTICE'] as $file) {
			self::assertFileExists(self::APP_DIR . "/lib/Vendor/Smalot/PdfParser/$file");
		}
	}

	/**
	 * The seam shards: each testsuite of phpunit.seam.xml, with the class files it lists and the
	 * directories it takes; null when the file does not parse.
	 *
	 * @return array<string, array{files: list<string>, directories: int}>|null
	 */
	private static function seamShards(string $xml): ?array {
		$doc = new DOMDocument();
		if ($xml === '' || !$doc->loadXML($xml, LIBXML_NOERROR | LIBXML_NOWARNING)) {
			return null;
		}
		$shards = [];
		foreach ($doc->getElementsByTagName('testsuite') as $suite) {
			$files = array_map(static fn ($file): string => trim($file->textContent), iterator_to_array($suite->getElementsByTagName('file')));
			$shards[$suite->getAttribute('name')] = ['files' => $files, 'directories' => $suite->getElementsByTagName('directory')->length];
		}
		return $shards;
	}

	/**
	 * What keeps a seam class from running in exactly one seam shard.
	 *
	 * @param list<string> $classes the seam class files, relative to the app's directory
	 * @return list<string> one line per class in no shard or in two, per listed file that is no
	 *                      seam class, and per shard that takes a directory instead of files
	 */
	private static function seamShardProblems(string $xml, array $classes): array {
		$shards = self::seamShards($xml);
		if ($shards === null) {
			return ['phpunit.seam.xml does not parse'];
		}
		$problems = [];
		$in = array_fill_keys($classes, []);
		foreach ($shards as $name => $shard) {
			if ($shard['directories'] > 0) {
				$problems[] = "shard $name takes a directory: list its class files one by one";
			}
			foreach ($shard['files'] as $file) {
				$in[$file][] = $name;
			}
		}
		foreach ($in as $class => $names) {
			if (!in_array($class, $classes, true)) {
				$problems[] = 'shard ' . implode(', ', $names) . " lists $class, which is no seam class";
			} elseif (count($names) !== 1) {
				$problems[] = "$class is in " . ($names === [] ? 'no shard' : 'shards ' . implode(', ', $names));
			}
		}
		return $problems;
	}

	/**
	 * @return array<string, array{string, list<string>}> a wrong phpunit.seam.xml for the seam classes
	 *                                                    ATest and BTest, and the problems it has
	 */
	public static function wrongSeamShardsProvider(): array {
		$shards = static fn (string ...$suites): string => '<phpunit><testsuites>' . implode('', $suites) . '</testsuites></phpunit>';
		$suite = static fn (string $name, string ...$entries): string => "<testsuite name=\"$name\">" . implode('', $entries) . '</testsuite>';
		$file = static fn (string $class): string => "<file>tests/seam/$class.php</file>";
		return [
			'a class in no shard' => [$shards($suite('suite-1', $file('ATest'))), ['tests/seam/BTest.php is in no shard']],
			'a class in two shards' => [$shards($suite('suite-1', $file('ATest'), $file('BTest')), $suite('suite-2', $file('BTest'))), ['tests/seam/BTest.php is in shards suite-1, suite-2']],
			'a class twice in one shard' => [$shards($suite('suite-1', $file('ATest'), $file('BTest'), $file('BTest'))), ['tests/seam/BTest.php is in shards suite-1, suite-1']],
			'a class commented out' => [$shards($suite('suite-1', $file('ATest'), '<!-- ' . $file('BTest') . ' -->')), ['tests/seam/BTest.php is in no shard']],
			'a shard that takes a directory' => [$shards($suite('suite-1', $file('ATest'), $file('BTest'), '<directory>tests/seam</directory>')), ['shard suite-1 takes a directory: list its class files one by one']],
			'a listed file that is no seam class' => [$shards($suite('suite-1', $file('ATest'), $file('BTest'), $file('CTest'))), ['shard suite-1 lists tests/seam/CTest.php, which is no seam class']],
			'no shard at all' => [$shards(), ['tests/seam/ATest.php is in no shard', 'tests/seam/BTest.php is in no shard']],
			'empty input' => ['', ['phpunit.seam.xml does not parse']],
			'input that is not XML' => ['<phpunit><testsuites>', ['phpunit.seam.xml does not parse']],
		];
	}

	/**
	 * The check below refuses each way a seam class misses its one shard.
	 *
	 * @param list<string> $expected
	 */
	#[DataProvider('wrongSeamShardsProvider')]
	public function testTheSeamShardCheckRefusesAClassOutsideExactlyOneShard(string $xml, array $expected): void {
		self::assertSame($expected, self::seamShardProblems($xml, ['tests/seam/ATest.php', 'tests/seam/BTest.php']));
	}

	/**
	 * Every seam class runs exactly once per CI run: phpunit.seam.xml lists it in one shard, ci.yml's
	 * seam job runs every shard, and the classes of the phases shard are exactly the ones in a group
	 * the Makefile's test-seam-phases runs, while the other shards run whole (gestion-aio#162, #97).
	 */
	public function testEverySeamClassIsInExactlyOneShardAndCiRunsEveryShard(): void {
		$classes = array_map(static fn (string $path): string => substr($path, strlen(self::APP_DIR) + 1), glob(self::APP_DIR . '/tests/seam/*Test.php'));
		self::assertNotEmpty($classes);
		$xml = (string)file_get_contents(self::APP_DIR . '/phpunit.seam.xml');
		self::assertSame([], self::seamShardProblems($xml, $classes));

		$shards = self::seamShards($xml);
		$ci = (string)file_get_contents(self::APP_DIR . '/.github/workflows/ci.yml');
		self::assertSame(1, preg_match('/^ +shard: \[([^\]]*)\]$/m', $ci, $matrix), "ci.yml's seam job must list its shards in one line");
		self::assertEqualsCanonicalizing(array_keys($shards), array_map('trim', explode(',', $matrix[1])), "ci.yml's seam matrix must run every shard of phpunit.seam.xml, and no other");

		$makefile = (string)file_get_contents(self::APP_DIR . '/Makefile');
		$grouped = [];
		foreach ($classes as $class) {
			if (preg_match_all("/^#\[Group\('([^']+)'\)\]$/m", (string)file_get_contents(self::APP_DIR . "/$class"), $groups) > 0) {
				$grouped[] = $class;
				foreach ($groups[1] as $group) {
					self::assertSame(1, preg_match('/ --group ' . preg_quote($group, '/') . '(?![\w-])/', $makefile), "$class is in group $group, which test-seam-phases must run");
				}
			}
		}
		self::assertEqualsCanonicalizing($grouped, $shards['phases']['files'] ?? [], 'the phases shard must list exactly the classes in a phase group');
	}
}
