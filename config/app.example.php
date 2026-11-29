<?php
declare(strict_types=1);
const APP_NAME = 'PrivateMail';
define('APP_ACCESS_PASSWORD', getenv('PRIVATEMAIL_ACCESS_PASSWORD') ?: '');
define('APP_PASSWORD_HASH', getenv('PRIVATEMAIL_PASSWORD_HASH') ?: '');
define('DB_PATH', PM_PRIVATE.'/database/privatemail.sqlite');
const SYNC_INTERVAL_SECONDS = 30;
const MAIL_PAGE_SIZE = 50;
