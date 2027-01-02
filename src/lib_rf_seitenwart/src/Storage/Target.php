<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart\Storage;

\defined('_JEXEC') or die;

/**
 * A place outside the web space where backup copies are kept (Google Drive, Nextcloud/WebDAV, ...).
 *
 * Uploads run in chunks over several runs. The upload state is a plain array that is stored as JSON
 * between runs; each target decides what it keeps in there.
 */
interface Target
{
    /** Short key used in the settings, e.g. "drive". */
    public function key(): string;

    /** Name shown to people, e.g. "Google Drive". */
    public function label(): string;

    /** Configured and connected, ready to upload. */
    public function ready(): bool;

    /** Why the target is not ready (shown in the status), empty when ready. */
    public function problem(): string;

    /** Smallest and preferred chunk size in bytes for this target. */
    public function chunkSize(int $wanted): int;

    /** Begins a new upload. */
    public function start(string $name, int $size, array $meta): array;

    /**
     * Where an interrupted upload has to continue. Returns -1 when the upload is already complete
     * and must be restarted from 0 when the target cannot resume.
     */
    public function resumeAt(array &$state, int $total): int;

    /** Sends one chunk; returns true when the file is complete. */
    public function put(array &$state, string $data, int $offset, int $total): bool;

    /** Throws away an unfinished upload (best effort). */
    public function abort(array $state): void;

    /**
     * Backup copies of this site, grouped per backup, newest first.
     *
     * @return array<string, array{time:string, files:array<int, array{id:string, name:string}>}>
     */
    public function listBackups(): array;

    public function delete(string $id): void;

    /** Link to the folder for people, or null. */
    public function link(): ?string;
}
