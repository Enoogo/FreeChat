<?php
declare(strict_types=1);

const APP_VERSION = '1.0.0';
const PROJECT_ROOT = __DIR__;
const STORAGE_ROOT = PROJECT_ROOT . DIRECTORY_SEPARATOR . 'storage';
const IMPORT_ROOT = STORAGE_ROOT . DIRECTORY_SEPARATOR . 'imports';
const UPLOAD_ROOT = STORAGE_ROOT . DIRECTORY_SEPARATOR . 'uploads';
const DB_FILE = STORAGE_ROOT . DIRECTORY_SEPARATOR . 'freechat.sqlite';
const MAX_UPLOAD_BYTES = 52428800;
const MAX_IMPORT_ZIP_BYTES = 536870912;
const MAX_IMPORT_ARCHIVE_BYTES = 2147483648;
const IMPORT_CHUNK_BYTES = 10485760;
const SESSION_COOKIE = 'freechat_session';
date_default_timezone_set('Asia/Shanghai');
