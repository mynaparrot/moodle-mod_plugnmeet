<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Knowledge source helper for the AI agent.
 *
 * @package    mod_plugnmeet
 * @author     Jibon L. Costa <jibon@mynaparrot.com>
 * @copyright  2026 MynaParrot
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_plugnmeet\helper;

use context_module;
use stored_file;

defined('MOODLE_INTERNAL') || die();

/**
 * Builds and validates the knowledge sources the AI agent reads.
 */
class KnowledgeSources {
    /** @var string File area holding the uploaded knowledge files. */
    public const FILEAREA = 'knowledge_file';

    /** @var int Maximum sources accepted by the plugNmeet server. */
    public const MAX_SOURCES = 20;

    /** @var int Maximum file size accepted by the plugNmeet server. */
    public const MAX_FILE_BYTES = 10485760;

    /** @var int Maximum number of uploaded files. */
    public const MAX_FILES = 20;

    /** @var int Maximum URL length accepted by the plugNmeet server. */
    public const MAX_URL_LENGTH = 1024;

    /** @var string[] File extensions the plugNmeet server can read. */
    public const SUPPORTED_EXTENSIONS = [
        '.pdf', '.doc', '.docx', '.xls', '.xlsx', '.ppt', '.pptx', '.png', '.jpg', '.jpeg', '.webp',
    ];

    /**
     * Returns the pluginfile URLs of the instance's knowledge files.
     *
     * @param context_module $context
     * @param int $instanceid
     * @return string[]
     */
    public static function get_file_urls(context_module $context, int $instanceid): array {
        $files = get_file_storage()->get_area_files(
            $context->id,
            'mod_plugnmeet',
            self::FILEAREA,
            $instanceid,
            'filename',
            false
        );

        $urls = [];
        foreach ($files as $file) {
            if ($file->is_directory() || !self::is_supported_file($file)) {
                continue;
            }

            $url = self::file_url($file);
            if (self::is_valid_url($url)) {
                $urls[] = $url;
            }
        }

        return $urls;
    }

    /**
     * Builds the signed pluginfile URL of one knowledge file.
     *
     * @param stored_file $file
     * @return string
     */
    public static function file_url(stored_file $file): string {
        global $CFG;

        $path = '/' . implode('/', [
            $file->get_contextid(),
            'mod_plugnmeet',
            self::FILEAREA,
            $file->get_itemid(),
            self::token($file),
            ltrim($file->get_filepath(), '/') . $file->get_filename(),
        ]);

        return \moodle_url::make_file_url($CFG->wwwroot . '/pluginfile.php', $path)->out(false);
    }

    /**
     * Signs one stored file.
     *
     * @param stored_file $file
     * @return string
     */
    public static function token(stored_file $file): string {
        global $CFG;

        return substr(hash_hmac('sha256', $file->get_pathnamehash(), $CFG->siteidentifier ?: $CFG->wwwroot), 0, 32);
    }

    /**
     * Checks a signed file token.
     *
     * @param stored_file $file
     * @param string $token
     * @return bool
     */
    public static function token_matches(stored_file $file, string $token): bool {
        return hash_equals(self::token($file), $token);
    }

    /**
     * Reports whether the file type is readable by the plugNmeet server.
     *
     * @param stored_file $file
     * @return bool
     */
    public static function is_supported_file(stored_file $file): bool {
        $extension = '.' . \core_text::strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION));
        return in_array($extension, self::SUPPORTED_EXTENSIONS, true);
    }

    /**
     * Splits and de-duplicates a textarea or array of URLs.
     *
     * @param string|array $value
     * @return string[]
     */
    public static function parse_urls($value): array {
        $items = is_array($value) ? $value : preg_split('/[\r\n]+/', (string)$value);

        $urls = [];
        foreach ($items as $item) {
            if (!is_scalar($item)) {
                continue;
            }

            $item = trim((string)$item);
            if ($item !== '' && !in_array($item, $urls, true)) {
                $urls[] = $item;
            }
        }

        return $urls;
    }

    /**
     * Validates a knowledge URL against the plugNmeet server rules.
     *
     * @param string $url
     * @return bool
     */
    public static function is_valid_url(string $url): bool {
        if ($url === '' || \core_text::strlen($url) > self::MAX_URL_LENGTH) {
            return false;
        }

        $parts = parse_url($url);
        if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https') {
            return false;
        }
        if (!empty($parts['user']) || !empty($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }

        $host = strtolower(rtrim($parts['host'] ?? '', '.'));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }
        if (
            !str_contains($host, '.') || $host === 'localhost' || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
        ) {
            return false;
        }

        if (isset($parts['port']) && (int)$parts['port'] !== 443) {
            return false;
        }
        if (str_contains($parts['path'] ?? '', '\\')) {
            return false;
        }
        foreach (explode('/', $parts['path'] ?? '') as $segment) {
            if ($segment === '..' || rawurldecode($segment) === '..') {
                return false;
            }
        }

        return true;
    }
}
