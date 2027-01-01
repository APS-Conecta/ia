// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Seam 2's plumbing: the throwaway instance (`make instance-up`) as an operator and a person reach
// it. Accounts are made through occ, a person's folder through WebDAV and their Destination (as an admin, for the time it takes) and Meetings through
// «IA»'s OCS API as their own client would, and the person logs in through the login form. Every account is fresh and removed afterwards.

const { expect, test: base } = require('@playwright/test')
const { execFileSync } = require('node:child_process')
const { randomBytes } = require('node:crypto')
const path = require('node:path')

/** The instance's address and compose project, as the Makefile exports them. */
const BASE = `http://localhost:${process.env.DEV_PORT || '8093'}`
const COMPOSE = ['compose', '-f', path.join(__dirname, '..', '..', 'compose.dev.yaml'), '-p', process.env.DEV_PROJECT || 'ia-dev']
/** «IA»'s page. */
const IA = '/index.php/apps/ia/'
/** The documents that an Editor's groups watch, whatever the filter. */
const DOCUMENTS = /\/api\/v1\/documents\?filter=/
/** The Document list, whatever its filters, and the list as an Excel file. */
const LIST = /\/api\/v1\/document-list$/
const EXCEL = /\/api\/v1\/document-list\/file$/
/** A question, and one of the person's topics. */
const SEARCH = /\/api\/v1\/search$/
const TOPIC = /\/api\/v1\/topics\/\d+$/
/** What «Quién la usa» of each section says of a group outside «Quiénes usan «IA»». */
const OUTSIDE = 'Quien no está en «Quiénes usan «IA»», en «General», no tiene «IA» aunque elijas aquí uno de sus grupos.'
/** What runs occ with its clock moved on, in the instance's Nextcloud container (Makefile, instance-up). */
const FAKETIME = '/usr/lib/x86_64-linux-gnu/faketime/libfaketime.so.1'

/** Runs occ in the instance's Nextcloud container, with $env set for it; answers its output. */
function occ(args, env = {}) {
	const flags = Object.keys(env).flatMap((name) => ['-e', name])
	return execFileSync('docker', [...COMPOSE, 'exec', '-T', ...flags, '--user', 'www-data', 'nextcloud', 'php', 'occ', ...args], { encoding: 'utf8', env: { ...process.env, ...env } })
}

/** The run engine's tick, as the scheduler runs its TimedJob, on a clock $minutes ahead of now. */
function tick(minutes) {
	const [job] = JSON.parse(occ(['background-job:list', '--class=OCA\\Ia\\BackgroundJob\\RunJob', '--output=json']))
	const at = new Date(Date.now() + minutes * 60_000).toISOString().slice(0, 19).replace('T', ' ')
	occ(['background-job:execute', '--force-execute', String(job.id)], { LD_PRELOAD: FAKETIME, FAKETIME: `@${at}`, FAKETIME_DONT_FAKE_MONOTONIC: '1', TZ: 'UTC' })
}

/** The failed sign-ins Nextcloud's brute-force protection recorded from the Unix time $start on, each as `action|time|account`. */
function failedSignIns(start) {
	const query = `SELECT action, to_timestamp(occurred), substring(metadata FROM '"user":"([^"]*)"') FROM oc_bruteforce_attempts WHERE occurred >= ${start} ORDER BY id`
	return execFileSync('docker', [...COMPOSE, 'exec', '-T', 'db', 'psql', '-U', 'nextcloud', '-d', 'nextcloud', '-tA', '-c', query], { encoding: 'utf8' }).split('\n').filter(Boolean)
}

/**
 * A fresh account, as { uid, password }, its display name $name when given. Nextcloud's welcome
 * wizard covers the page of an account until it has seen the wizard's version: these accounts have
 * seen them all.
 */
function person(name = undefined) {
	const uid = `escriba-${Date.now().toString(36)}-${randomBytes(3).toString('hex')}`
	const password = `Ia-${randomBytes(12).toString('hex')}`
	occ(['user:add', '--password-from-env', ...(name === undefined ? [] : [`--display-name=${name}`]), uid], { OC_PASS: password })
	occ(['user:setting', uid, 'firstrunwizard', 'show', '999.0.0'])
	return { uid, password }
}

/** How many requests the web server still works on whose page has left: connections to its port 80 (0050) that the browser closed and it has not (state 08, CLOSE_WAIT). */
function leftBehind() {
	const connections = execFileSync('docker', [...COMPOSE, 'exec', '-T', 'nextcloud', 'cat', '/proc/net/tcp', '/proc/net/tcp6'], { encoding: 'utf8' })
	return connections.match(/:0050 \w+:\w+ 08 /g)?.length ?? 0
}

/**
 * Removes the account $uid made by person(), its pages closed or gone elsewhere, once the server is done
 * with what they had sent: for up to 10 seconds after occ removes an account, Nextcloud records each
 * request of its session as a failed sign-in.
 */
async function remove(uid) {
	await expect.poll(leftBehind, { message: 'requests the server still works on after their page left', timeout: 30_000 }).toBe(0)
	occ(['user:delete', uid])
}

/** Closes $context's pages, which would go on asking, then removes their account $uid. */
async function closeAndRemove(context, uid) {
	await Promise.all(context.pages().map((page) => page.close()))
	await remove(uid)
}

/**
 * Playwright's test, with each test's person as `who`, a fresh account made by person(), and its
 * admin as `admin`, one in the admin group; each removed afterwards, once the test's pages are closed.
 */
const test = base.extend({
	who: async ({ context }, use) => {
		const who = person()
		await use(who)
		await closeAndRemove(context, who.uid)
	},
	admin: async ({ context }, use) => {
		const admin = person()
		occ(['group:adduser', 'admin', admin.uid])
		await use(admin)
		await closeAndRemove(context, admin.uid)
	},
})

/** $who's Basic credentials, as their client sends them. */
const credentials = (who) => ({ Authorization: 'Basic ' + Buffer.from(`${who.uid}:${who.password}`).toString('base64') })

/** $who's file or folder $name in WebDAV, each part of its path encoded. */
const dav = (who, name) => `/remote.php/dav/files/${who.uid}/${name.split('/').map(encodeURIComponent).join('/')}`

/** Puts $content at $who's file $name, as their client would. */
async function put(who, name, content) {
	const response = await fetch(BASE + dav(who, name), { method: 'PUT', body: content, headers: credentials(who) })
	expect(response.ok, `PUT ${name} answered ${response.status}`).toBe(true)
}

/** The file id of $who's file or folder $name, through WebDAV as their client would ask it. */
async function fileId(who, name) {
	const found = await fetch(BASE + dav(who, name), {
		method: 'PROPFIND',
		headers: { ...credentials(who), Depth: '0', 'Content-Type': 'application/xml' },
		body: '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>',
	})
	expect(found.status, `PROPFIND ${name}`).toBe(207)
	return Number(/<oc:fileid>(\d+)<\/oc:fileid>/.exec(await found.text())[1])
}

/** Makes the folder $name in $who's Files, through WebDAV as their client would, and answers its file id. */
async function folder(who, name) {
	const made = await fetch(BASE + dav(who, name), { method: 'MKCOL', headers: credentials(who) })
	expect(made.status, `MKCOL ${name}`).toBe(201)
	return fileId(who, name)
}

/** The file at $path in $who's Files, through WebDAV as their client would: { status, body }. */
async function download(who, path) {
	const response = await fetch(`${BASE}/remote.php/dav/files/${who.uid}/${path.split('/').map(encodeURIComponent).join('/')}`, { headers: credentials(who) })
	return { status: response.status, body: Buffer.from(await response.arrayBuffer()) }
}

/** Puts $content at $who's file $name and reads it into the index; its file id. */
async function indexed(who, name, content) {
	await put(who, name, content)
	const id = await fileId(who, name)
	occ(['ia:index', String(id)])
	return id
}

/** $data in the OCS envelope, as «IA»'s API answers, for a page.route stub's fulfil. */
const ocsAnswer = (data) => ({ json: { ocs: { meta: { status: 'ok', statuscode: 200, message: 'OK' }, data } } })

/**
 * Calls «IA»'s OCS API at $path as $who's client does, with $body as JSON, or as it is when it is a
 * Buffer (a Piece's WAV); answers { status, data }, data out of the OCS envelope.
 */
async function ocs(who, method, path, body = undefined) {
	const raw = Buffer.isBuffer(body)
	const response = await fetch(`${BASE}/ocs/v2.php/apps/ia/api/v1/${path}`, {
		method,
		headers: { ...credentials(who), 'OCS-APIRequest': 'true', Accept: 'application/json', ...(body === undefined ? {} : { 'Content-Type': raw ? 'audio/wav' : 'application/json' }) },
		body: body === undefined || raw ? body : JSON.stringify(body),
	})
	return { status: response.status, data: (await response.json()).ocs.data }
}

/** Makes the folder $id a Destination through «IA»'s OCS API, as an admin does: $who is an admin only while it is added, unless they already are. */
async function destination(who, id) {
	let added = await ocs(who, 'POST', 'destinations', { folder: id })
	if (added.status === 403) {
		occ(['group:adduser', 'admin', who.uid])
		try {
			added = await ocs(who, 'POST', 'destinations', { folder: id })
		} finally {
			occ(['group:removeuser', 'admin', who.uid])
		}
	}
	expect([200, 201], 'adding a Destination').toContain(added.status)
}

/** Makes the group $group with $who in it, and a team folder at each of $paths that it reads and writes in; their ids. */
function teamFolders(who, group, paths) {
	occ(['group:add', group])
	occ(['group:adduser', group, who.uid])
	return paths.map((path) => {
		const id = occ(['groupfolders:create', path]).trim()
		occ(['groupfolders:group', id, group, 'read', 'write'])
		return id
	})
}

/** Deletes what teamFolders() made: the team folders $ids, with all that is in them, and the group $group. */
function removeTeamFolders(group, ids) {
	ids.forEach((id) => occ(['groupfolders:delete', '--force', id]))
	occ(['group:delete', group])
}

/** Opens «IA» at $hash afresh: a goto that only changes the hash keeps the page and asks nothing again. */
async function open(page, hash = '') {
	await page.goto('about:blank')
	await page.goto(IA + hash)
}

/** Whether the part of the page $selector names and the page's tabs fit the window with no sideways scroll. */
const fits = (page, selector = 'main') => page.evaluate((selector) => [document.querySelector(selector), ...document.querySelectorAll('[role=tab]')].every((element) => element.getBoundingClientRect().right <= window.innerWidth && element.scrollWidth <= element.clientWidth + 1), selector)

/** Presses Tab until $target has the focus, at most $limit times. */
async function tabTo(page, target, limit = 25) {
	for (let pressed = 0; pressed < limit; pressed++) {
		if (await target.evaluate((element) => element === document.activeElement)) {
			return
		}
		await page.keyboard.press('Tab')
	}
	await expect(target).toBeFocused()
}

/** The texts and controls under $selector that cover one another, as pairs; fails when there are none to look at. */
function covered(page, selector) {
	return page.evaluate((selector) => {
		const parts = [...document.querySelectorAll(selector)].flatMap((root) => [...root.querySelectorAll('a, button, input, label, strong, blockquote, .ia-hint, .nc-chip')])
			.filter((part) => part.getClientRects().length > 0)
		if (parts.length === 0) {
			throw new Error(`nothing to look at under ${selector}`)
		}
		const over = (a, b) => Math.min(a.right, b.right) - Math.max(a.left, b.left) > 1 && Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > 1
		return parts.flatMap((a, i) => parts.slice(i + 1).filter((b) => !a.contains(b) && !b.contains(a) && over(a.getBoundingClientRect(), b.getBoundingClientRect())).map((b) => `${a.textContent.trim()} / ${b.textContent.trim()}`))
	}, selector)
}

/** What «Estado» and «General» show beside one of their terms («Modelo de voz», «Libre» …). */
const shown = (page, term) => page.locator('dt', { hasText: new RegExp(`^${term}$`) }).locator('xpath=following-sibling::dd[1]')

/** The sidebar titled $title. */
const sidebar = (page, title) => page.getByRole('complementary').filter({ has: page.getByRole('heading', { name: title }) })

/** The notice that says $text and offers «Deshacer»; a screen reader's own line says it too. */
const notice = (page, text) => page.getByRole('alert').filter({ hasText: text })
const undo = (page) => page.getByRole('button', { name: 'Deshacer', exact: true })

/** Logs $who in through the login form and opens «IA» at $hash. */
async function login(page, who, hash = '') {
	await page.goto('/login')
	await page.fill('input[name=user]', who.uid)
	await page.fill('input[name=password]', who.password)
	await page.click('button[type=submit]')
	await page.waitForURL(/\/apps\//)
	await page.goto(IA + hash)
}

/**
 * Opens «IA» as an admin and answers whether its navigation offers the section $name, once it shows
 * the footer's «Configuración»: both come from the same answer about the caller.
 */
async function offered(page, name) {
	await open(page)
	await expect(page.locator('a[href="#configuracion"]')).toBeVisible()
	return page.getByRole('link', { name, exact: true }).isVisible()
}

/** What $page asks for at $address while it does $act, once it is answered. */
async function asking(page, address, act) {
	const [response] = await Promise.all([page.waitForResponse(address), act()])
	await response.finished()
	return response.request().postDataJSON()
}

/** Waits for the next save at $address and answers its request's body and its response's status. */
async function saved(page, address) {
	const response = await page.waitForResponse((response) => address.test(response.url()) && response.request().method() === 'PUT')
	return { body: response.request().postDataJSON(), status: response.status() }
}

/** Flips the switch $label, as a person clicks its label, and answers the save's request and response at $address. */
async function flip(page, label, address) {
	const save = saved(page, address)
	await page.getByText(label, { exact: true }).click()
	return save
}

module.exports = { BASE, DOCUMENTS, EXCEL, IA, LIST, OUTSIDE, SEARCH, TOPIC, asking, closeAndRemove, covered, credentials, dav, destination, download, failedSignIns, fileId, fits, flip, folder, indexed, login, notice, occ, ocs, ocsAnswer, offered, open, person, put, remove, removeTeamFolders, saved, shown, sidebar, tabTo, teamFolders, test, tick, undo }
