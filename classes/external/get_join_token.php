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
 * External API for getting a join token.
 *
 * @package    mod_plugnmeet
 * @author     Jibon L. Costa <jibon@mynaparrot.com>
 * @copyright  2026 MynaParrot
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_plugnmeet\external;

use external_api;
use external_function_parameters;
use external_value;
use context_module;
use core_external\external_single_structure;
use mod_plugnmeet\helper\plugNmeetConnect;
use mod_plugnmeet\helper\RoomHelper;
use mod_plugnmeet\helper\ExtensionManager;
use Mynaparrot\PlugnmeetProto\AIAgentSessionSummary;
use Mynaparrot\PlugnmeetProto\UserMetadata;
use Exception;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/externallib.php');

/**
 * Class for getting a join token external API.
 */
class get_join_token extends external_api {
    /**
     * Parameters for the execute method.
     * @return external_function_parameters
     */
    public static function execute_parameters() {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module ID', VALUE_REQUIRED),
            'guestname' => new external_value(PARAM_TEXT, 'Guest name', VALUE_DEFAULT, ''),
            'expiry' => new external_value(PARAM_INT, 'Guest token expiry', VALUE_DEFAULT, 0),
            'sig' => new external_value(PARAM_ALPHANUM, 'Guest token signature', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Get a join token for the current user.
     * @param int $cmid The course module ID.
     * @param string $guestname The guest name.
     * @param int $expiry Guest token expiry.
     * @param string $sig Guest token signature.
     * @return array
     * @throws \Exception
     */
    public static function execute(int $cmid, string $guestname = '', int $expiry = 0, string $sig = '') {
        global $DB, $USER;

        $cm = get_coursemodule_from_id('plugnmeet', $cmid, 0, false, MUST_EXIST);
        $context = context_module::instance($cm->id);
        $plugnmeet = $DB->get_record('plugnmeet', ['id' => $cm->instance], '*', MUST_EXIST);
        $config = get_config('mod_plugnmeet');

        $roommetadata = json_decode($plugnmeet->roommetadata ?? '', true) ?: [];
        $activitymode = $roommetadata['activity_mode'] ?? 'conference';
        $enableaiagent = (bool)(get_config('mod_plugnmeet', 'enable_ai_agent') ?? 1);
        $isaitutor = $enableaiagent && ($activitymode === 'ai_tutor');

        $isguest = false;
        if (!isloggedin() || isguestuser()) {
            $isguest = true;

            // 1. Global Security Check: Is guest access allowed site-wide?
            if (isset($config->allow_guest_global) && $config->allow_guest_global == 0) {
                return ['status' => false, 'msg' => get_string('guest_access_denied', 'mod_plugnmeet')];
            }

            if (empty($guestname) || empty($expiry) || empty($sig)) {
                return ['status' => false, 'msg' => get_string('invalid_guest_token', 'mod_plugnmeet')];
            }
            // Cap the guest display name length.
            $guestname = substr(trim($guestname), 0, 100);
            if (empty($plugnmeet->allow_guest) || empty($plugnmeet->guest_token)) {
                return ['status' => false, 'msg' => get_string('guest_access_denied', 'mod_plugnmeet')];
            }

            // 2. Validate Signature.
            $expectedsig = sha1($cm->id . $plugnmeet->guest_token . $expiry);
            if (!hash_equals($expectedsig, $sig)) {
                return ['status' => false, 'msg' => get_string('invalid_guest_token', 'mod_plugnmeet')];
            }

            // 3. Check Expiration.
            if (time() > $expiry) {
                return ['status' => false, 'msg' => get_string('guest_link_expired', 'mod_plugnmeet')];
            }
        } else {
            self::validate_context($context);
            require_capability('mod/plugnmeet:view', $context);
        }

        // Check availability.
        $timenow = time();
        $isadmin = !$isguest && has_capability('mod/plugnmeet:manage', $context);

        if ($plugnmeet->available && $timenow < $plugnmeet->available && !$isadmin) {
            return [
                'status' => false,
                'msg' => get_string('session_not_started_yet', 'mod_plugnmeet'),
            ];
        }

        if ($plugnmeet->deadline && $timenow > $plugnmeet->deadline) {
            return [
                'status' => false,
                'msg' => get_string('session_ended', 'mod_plugnmeet'),
            ];
        }

        $connect = new plugNmeetConnect($config);

        // 1. Check if room is active.
        try {
            $isactiveres = $connect->isRoomActive($plugnmeet->roomid);
            if (!$isactiveres->getStatus()) {
                RoomHelper::write_log_event($plugnmeet->id, 'get_join_token:isRoomActive', $isactiveres->getMsg());
                return [
                    'status' => false,
                    'msg' => RoomHelper::get_response_error($isactiveres, get_string('room_subject', 'mod_plugnmeet')),
                ];
            }
        } catch (\Exception $e) {
            return [
                'status' => false,
                'msg' => html_entity_decode(strip_tags($e->getMessage())),
            ];
        }

        if (!$isactiveres->getIsActive()) {
            // Room is not active.
            // AI tutor rooms can be started by anyone allowed in, guests included.
            if ($isguest && !$isaitutor) {
                return [
                    'status' => false,
                    'msg' => get_string('moderator_not_joined', 'mod_plugnmeet'),
                ];
            }

            if (!$isadmin && !$isaitutor) {
                $moderatorjoinfirst = $roommetadata['room_features']['moderator_join_first'] ?? 0;

                if ($moderatorjoinfirst) {
                    return [
                        'status' => false,
                        'msg' => get_string('moderator_not_joined', 'mod_plugnmeet'),
                    ];
                }
            }

            // Room is not active but user is admin or moderator_join_first is disabled.
            // Create the room first.
            $createres = create_room::execute($plugnmeet->id, $isguest);
            if (!$createres['status']) {
                return $createres;
            }
        }

        // 2. Get join token.
        $usermetadata = null;
        if ($isguest) {
            $name = $guestname;
            // Generate userId using a hash of the session ID for uniqueness within the browser session.
            $userid = 'guest_' . session_id();
        } else {
            $name = fullname($USER);
            $userid = (string)$USER->id;

            $usermetadata = new UserMetadata();
            $usermetadata->setExUserId((string)$USER->id);

            // Continue from where the previous AI session stopped.
            $hasaiagent = !empty($roommetadata['insights_features']['ai_agent_features']['is_allow']);
            if (!empty($roommetadata['enable_continuity'] ?? 1) && ($isaitutor || $hasaiagent)) {
                $statsrecord = $DB->get_record('plugnmeet_user_stats', [
                    'plugnmeetid' => $plugnmeet->id,
                    'userid' => $USER->id,
                ], 'statsdata');
                if ($statsrecord && !empty($statsrecord->statsdata)) {
                    $statsdata = json_decode($statsrecord->statsdata, true) ?: [];
                    $prevcontext = $statsdata['ai_session_summary']['previous_session_context'] ?? null;
                    if (is_array($prevcontext)) {
                        $hasevaluation = !empty($prevcontext['evaluation']);
                        $hascontinuation = !empty($prevcontext['continuation']);
                        $hasnarrative = trim((string)($prevcontext['narrative_summary'] ?? '')) !== '';
                        if ($hasevaluation || $hascontinuation || $hasnarrative) {
                            try {
                                $json = json_encode(
                                    $prevcontext,
                                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
                                );
                                $summary = new AIAgentSessionSummary();
                                $summary->mergeFromJsonString($json, true);
                                $usermetadata->setPreviousSessionContext($summary->serializeToJsonString());
                            } catch (Exception $e) {
                                // Never expose the stored context; join without continuity.
                                debugging(
                                    'mod_plugnmeet: skipping previous session context (' . get_class($e) . ')',
                                    DEBUG_DEVELOPER
                                );
                            }
                        }
                    }
                }
            }
        }

        // Prepare initial join token parameters.
        $jointokenoptions = [
            'roomid' => $plugnmeet->roomid,
            'username' => $name,
            'userid' => $userid,
            'isadmin' => $isadmin,
            'ishidden' => false,
            'usermetadata' => $usermetadata,
            'locksettings' => null,
        ];

        // Allow extensions to modify join token parameters.
        try {
            foreach (ExtensionManager::get_room_options_addons() as $addon) {
                $jointokenoptions = $addon->modify_room_options('get_join_token', $jointokenoptions, $plugnmeet, $context);
            }
        } catch (Exception $e) {
            debugging('Error in PlugNmeet subplugin modify_room_options (get_join_token): ' . $e->getMessage(), DEBUG_DEVELOPER);
            RoomHelper::write_log_event($plugnmeet->id, 'get_join_token_modify_room_options', $e->getMessage());
        }

        // Extract potentially modified values.
        $finalroomid = $jointokenoptions['roomid'];
        $finalusername = $jointokenoptions['username'];
        $finaluserid = $jointokenoptions['userid'];
        $finalisadmin = $jointokenoptions['isadmin'];
        $finalishidden = $jointokenoptions['ishidden'];
        $finalusermetadata = $jointokenoptions['usermetadata'];
        $finallocksettings = $jointokenoptions['locksettings'];

        try {
            $res = $connect->getJoinToken(
                $finalroomid,
                $finalusername,
                $finaluserid,
                $finalisadmin,
                $finalishidden,
                $finalusermetadata,
                $finallocksettings
            );
            if (!$res->getStatus()) {
                RoomHelper::write_log_event($plugnmeet->id, 'get_join_token', $res->getMsg());
            }
        } catch (\Exception $e) {
            return [
                'status' => false,
                'msg' => html_entity_decode(strip_tags($e->getMessage())),
            ];
        }

        $result = ['status' => $res->getStatus(), 'msg' => RoomHelper::get_response_error($res, get_string('room_subject', 'mod_plugnmeet'))];
        if ($result['status']) {
            // Generate meeting URL.
            $serverurl = rtrim($config->plugnmeet_server_url, '/');
            if ($config->client_load === "1") {
                $result['url'] = (new \moodle_url('/mod/plugnmeet/conference.php', [
                    'access_token' => $res->getToken(),
                    'id' => $cm->id,
                ]))->out(false);
            } else {
                $result['url'] = $serverurl . '/?access_token=' . $res->getToken();
            }
        }

        return $result;
    }

    /**
     * Returns description of the execute method.
     * @return external_single_structure
     */
    public static function execute_returns() {
        return new external_single_structure([
            'status' => new external_value(PARAM_BOOL, 'Status of the request'),
            'msg' => new external_value(PARAM_TEXT, 'Status message'),
            'url' => new external_value(PARAM_RAW, 'Meeting URL', VALUE_OPTIONAL),
        ]);
    }
}
