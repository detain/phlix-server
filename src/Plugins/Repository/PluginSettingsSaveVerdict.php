<?php

/**
 * Phlix media server component: Repository.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Plugins\Repository;

/**
 * The classified outcome of one compare-and-swap settings save performed by
 * {@see PluginSettingsRepository::saveIfCurrent()}.
 *
 * ## WHY THIS TYPE EXISTS (finding phlix-server-plugins-010)
 *
 * `plugin_settings` rows are whole-row `json` documents, and the legacy
 * {@see PluginSettingsRepository::save()} door writes one unconditionally:
 * whoever saves last wins outright, and every key the loser held but the
 * winner did not re-emit is gone with no signal to either writer. A typed
 * verdict is the minimum honest answer to "did MY write land?" — a bool conflates
 * "you lost the race, your keys are still safe, re-read and retry" with
 * "you wrote", which is precisely the conflation that let the silent loss hide.
 *
 * The two cases are total: any CAS call ends in exactly one of them.
 *
 * @package Phlix\Plugins\Repository
 * @since 0.102.0
 */
enum PluginSettingsSaveVerdict: string
{
    /**
     * The write landed — or was verified to be a benign no-op: the row already
     * held exactly this document under the same revision (a re-save within the
     * `updated_at` second-granularity window). Either way the stored document
     * is the one the caller sent and the caller's anchor stayed current.
     */
    case Saved = 'saved';

    /**
     * Another writer moved the row's revision between the caller's read and
     * this save, so the write was NOT applied and nothing was lost. The caller
     * should re-read with {@see PluginSettingsRepository::get()} plus
     * {@see PluginSettingsRepository::revision()}, re-apply its intent over the
     * current document (honouring the write contract), and retry — or surface
     * a conflict ("settings were changed elsewhere; reload and save again") to
     * the operator instead of overwriting their work.
     */
    case Conflict = 'conflict';
}
