// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Seam 2's plumbing: the throwaway instance (`make instance-up`) as an operator and a person reach
// it. Accounts are made through occ, a person's folder through WebDAV as their own client would,
// and the person logs in through the login form. Every account is fresh and removed afterwards.

const { execFileSync } = require('node:child_process')
const { randomBytes } = require('node:crypto')
const path = require('node:path')
const { expect } = require('@playwright/test')

/** The instance's address and compose project, as the Makefile exports them. */
const BASE = `http://localhost:${process.env.DEV_PORT || '8093'}`
const COMPOSE = ['compose', '-f', path.join(__dirname, '..', '..', 'compose.dev.yaml'), '-p', process.env.DEV_PROJECT || 'ia-dev']
/** «IA»'s page. */
const IA = '/index.php/apps/ia/'

/** Runs occ in the instance's Nextcloud container, with $env set for it; answers its output. */
function occ(args, env = {}) {
	const flags = Object.keys(env).flatMap((name) => ['-e', name])
	return execFileSync('docker', [...COMPOSE, 'exec', '-T', ...flags, '--user', 'www-data', 'nextcloud', 'php', 'occ', ...args], { encoding: 'utf8', env: { ...process.env, ...env } })
}

/**
 * A fresh account, as { uid, password }. Nextcloud's welcome wizard covers the page of an account
 * until it has seen the wizard's version: these accounts have seen them all.
 */
function person() {
	const uid = `escriba-${Date.now().toString(36)}-${randomBytes(3).toString('hex')}`
	const password = `Ia-${randomBytes(12).toString('hex')}`
	occ(['user:add', '--password-from-env', uid], { OC_PASS: password })
	occ(['user:setting', uid, 'firstrunwizard', 'show', '999.0.0'])
	return { uid, password }
}

/** Removes the account $uid made by person(). */
function remove(uid) {
	occ(['user:delete', uid])
}

/** The Authorization header of $who's client. */
const basic = (who) => ({ Authorization: 'Basic ' + Buffer.from(`${who.uid}:${who.password}`).toString('base64') })

/** $who's file or folder $name in WebDAV, each part of its path encoded. */
const dav = (who, name) => `/remote.php/dav/files/${who.uid}/${name.split('/').map(encodeURIComponent).join('/')}`

/** Makes the folder $name in $who's Files, through WebDAV as their client would. */
async function folder(who, name) {
	const response = await fetch(BASE + dav(who, name), {
		method: 'MKCOL',
		headers: basic(who),
	})
	expect(response.status, `MKCOL ${name}`).toBe(201)
}

/** Logs $who in through the login form and opens «IA» at $hash. */
async function login(page, who, hash = '') {
	await page.goto('/login')
	await page.fill('input[name=user]', who.uid)
	await page.fill('input[name=password]', who.password)
	await page.click('button[type=submit]')
	await page.waitForURL(/\/apps\//)
	await page.goto(IA + hash)
}

module.exports = { BASE, basic, dav, folder, login, occ, person, remove }
