<?php

/**
 * @package     RfSeitenwart
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace Rfleischer\RfSeitenwart\Security;

use Joomla\CMS\Factory;
use Rfleischer\RfSeitenwart\Config;
use Rfleischer\RfSeitenwart\Log;

\defined('_JEXEC') or die;

/** Mails about security findings (settings "Mail bei Auffälligkeiten" and "Mail an"); never throws. */
final class Notifier
{
    public static function send(string $subject, string $body): void
    {
        if (!Config::bool('scan_mail', true)) {
            return;
        }

        try {
            $app = Factory::getApplication();
            $to  = trim((string) Config::get('scan_mail_to', '')) ?: (string) $app->get('mailfrom');

            if ($to === '') {
                return;
            }

            $mailer = class_exists('Joomla\\CMS\\Mail\\MailerFactoryInterface') || interface_exists('Joomla\\CMS\\Mail\\MailerFactoryInterface')
                ? Factory::getContainer()->get('Joomla\\CMS\\Mail\\MailerFactoryInterface')->createMailer()
                : Factory::getMailer();

            $mailer->addRecipient($to);
            $mailer->setSubject($subject);
            $mailer->setBody($body);
            $mailer->send();
        } catch (\Throwable $e) {
            Log::warning('Mail zur Sicherheit konnte nicht gesendet werden: ' . $e->getMessage());
        }
    }
}
