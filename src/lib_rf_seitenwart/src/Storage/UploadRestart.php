<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart\Storage;

\defined('_JEXEC') or die;

/** The target lost the unfinished upload; it has to start again from the beginning. */
final class UploadRestart extends \RuntimeException
{
}
