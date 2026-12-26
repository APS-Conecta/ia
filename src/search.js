// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// What an Answer source of «Buscar en documentos» reads as.

import { fullDate } from './bulletins.js'

/**
 * Where an Answer source says it and when: «Artículo 13, página 4 · 12 de noviembre de 2026».
 *
 * @param source
 */
export const whereText = (source) => `${source.place} · ${fullDate(source.date)}`
