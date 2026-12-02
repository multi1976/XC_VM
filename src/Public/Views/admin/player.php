<?php

use XcVm\Core\Auth\PageAuthorization;
use XcVm\Core\Auth\SessionManager;
use XcVm\Core\Cluster\ViewerKey;
use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Http\RequestManager;
use XcVm\Core\Util\AdminHelpers;
use XcVm\Core\Util\NetworkUtils;
use XcVm\Core\Localization\Translator;
use XcVm\Infrastructure\Bootstrap\AdminScopeBootstrap;

SessionManager::start('admin');
SessionManager::requireAuth();
global $db, $rSettings, $rMobile, $rServers, $rProxyServers, $rDetect,
    $rTimeout, $rProtocol, $allServers, $rPermissions, $allowedLangs,
    $rServerError, $allServersHealthy, $updateRequired, $rUserInfo,
    $_STATUS, $customScript, $language;
$language = Translator::class;
AdminScopeBootstrap::hydrateAdminContext();

if (RequestManager::has('id')) {
    if (PageAuthorization::checkPermissions()) {
        $rExpires = time() + 14400;
        $rTokenData = array('session_id' => session_id(), 'expires' => $rExpires, 'stream_id' => intval(RequestManager::get('id')), 'ip' => NetworkUtils::getUserIP());

        if (RequestManager::has('container')) {
            $rTokenData['container'] = RequestManager::get('container');
        }

        if (RequestManager::has('start')) {
            $rTokenData['start'] = RequestManager::get('start');
        }

        if (RequestManager::has('duration')) {
            $rTokenData['duration'] = RequestManager::get('duration');
        }

        $streamType = (in_array(RequestManager::get('type'), array('live', 'timeshift')) ? 'hls' : preg_replace('/[^A-Za-z0-9 ]/', '', $rTokenData['container']));

        if (in_array(RequestManager::get('type'), array('live', 'timeshift'))) {
            $db->query('SELECT `server_id`, `on_demand` FROM `streams_servers` WHERE ((`streams_servers`.`monitor_pid` > 0 AND `streams_servers`.`pid` > 0) OR (`streams_servers`.`on_demand` = 1)) AND `stream_id` = ?;', RequestManager::get('id'));
        } else {
            $db->query('SELECT `server_id`, `on_demand` FROM `streams_servers` LEFT JOIN `streams` ON `streams`.`id` = `streams_servers`.`stream_id` WHERE (`streams`.`direct_source` = 0 AND `streams_servers`.`pid` > 0 AND `streams_servers`.`to_analyze` = 0 AND `streams_servers`.`stream_status` <> 1) AND `stream_id` = ?;', RequestManager::get('id'));
        }

        $rServerID = null;

        foreach ($db->get_rows() as $rRow) {
            if ($rRow['server_id'] == SERVER_ID || !$rServerID) {
                $rServerID = $rRow['server_id'];
            }
        }

        if ($rServerID) {
            $rUIToken = ViewerKey::mint(json_encode($rTokenData), $rServers, (int) $rServerID, SettingsManager::getAll());

            // An on-demand stream starts on the browser's first request: the
            // uitoken path of admin/live runs the same start, so MAIN sends the
            // node no stream password.
            $rURL = $rProtocol . '://' . (($rServers[$rServerID]['domain_name'] ? explode(',', $rServers[$rServerID]['domain_name'])[0] : $rServers[$rServerID]['server_ip'])) . ':' . ((AdminHelpers::issecure() ? $rServers[$rServerID]['https_broadcast_port'] : $rServers[$rServerID]['http_broadcast_port'])) . '/admin/' . ((RequestManager::get('type') == 'live' ? 'live' : (RequestManager::get('type') == 'timeshift' ? 'timeshift' : 'vod'))) . '?uitoken=' . $rUIToken . ((RequestManager::get('type') == 'live' ? '&extension=.m3u8' : ''));

            // canPlayType() rejects made-up MIMEs like video/mkv, so unknown containers
            // are declared as video/mp4 — the browser sniffs the real container itself.
            $rMimeMap = array(
                'mp4'  => 'video/mp4',
                'm4v' => 'video/mp4',
                'mov' => 'video/mp4',
                'webm' => 'video/webm',
                'ogg' => 'video/ogg',
                'ogv' => 'video/ogg',
            );
            $rMime = ($streamType === 'hls')
                ? 'application/x-mpegURL'
                : ($rMimeMap[strtolower($streamType)] ?? 'video/mp4');
            // A movie or an episode kept as an MPEG-TS file (a symlink to a .ts
            // source keeps that container): browsers play TS only inside HLS, so
            // mpegts.js plays the file through Media Source Extensions instead.
            $rPlayTs = $streamType !== 'hls' && strtolower($streamType) === 'ts';
            $rPlayerCfg = json_encode(array(
                'url' => $rURL,
                'mime' => $rMime,
                'ts' => $rPlayTs,
                'container' => strtolower($streamType),
            ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);

?>
            <html>

            <head>
                <script src="assets/js/vendor.min.js"></script>
                <link rel="stylesheet" href="assets/vendor/libs/videojs/video-js.min.css">
                <script src="assets/vendor/libs/videojs/video.min.js"></script>
                <?php if ($rPlayTs): ?>
                    <script src="assets/vendor/libs/mpegts/mpegts.min.js"></script>
                <?php endif; ?>
                <style>
                    html,
                    body {
                        margin: 0;
                        padding: 0;
                        width: 100%;
                        height: 100%;
                        overflow: hidden;
                        background: #000;
                    }

                    #ts__player {
                        width: 100%;
                        height: 100%;
                        background: #000;
                    }

                    #player__note {
                        position: absolute;
                        left: 0;
                        right: 0;
                        bottom: 0;
                        padding: 14px 16px;
                        background: rgba(0, 0, 0, .82);
                        color: #f1f1f1;
                        font: 14px/1.45 system-ui, sans-serif;
                        z-index: 10;
                    }

                    /* Our note says it better, with the VLC link. */
                    .vjs-error .vjs-error-display {
                        display: none;
                    }

                    #player__note[hidden] {
                        display: none;
                    }

                    #player__note button {
                        margin: 8px 8px 0 0;
                        padding: 6px 12px;
                        border: 0;
                        border-radius: 6px;
                        background: #3b6fd4;
                        color: #fff;
                        font: inherit;
                        cursor: pointer;
                    }
                </style>
            </head>

            <body>
                <?php if ($rPlayTs): ?>
                    <video id="ts__player" controls autoplay playsinline></video>
                <?php else: ?>
                    <video id="now__playing__player" class="video-js vjs-big-play-centered" controls preload="auto"></video>
                <?php endif; ?>
                <div id="player__note" role="status" hidden>
                    <div id="player__note_text"></div>
                    <button type="button" id="player__copy">Copy link for VLC</button><span id="player__copied"></span>
                </div>
                <script>
                    (function() {
                        var cfg = <?php echo $rPlayerCfg; ?>;

                        // What a browser cannot play is said plainly, with the link to
                        // open in VLC (valid for this session and this IP for a few hours).
                        function note(text) {
                            document.getElementById('player__note_text').textContent = text;
                            document.getElementById('player__note').hidden = false;
                        }
                        document.getElementById('player__copy').addEventListener('click', function() {
                            var done = function() { document.getElementById('player__copied').textContent = ' Copied.'; };
                            if (navigator.clipboard && window.isSecureContext) {
                                navigator.clipboard.writeText(cfg.url).then(done, function() { window.prompt('Copy the link:', cfg.url); });
                            } else {
                                window.prompt('Copy the link:', cfg.url);
                            }
                        });
                        function failed() {
                            if (cfg.container === 'mkv' || cfg.container === 'avi' || cfg.container === 'wmv' || cfg.container === 'flv') {
                                note('This browser cannot play a .' + cfg.container + ' file. The file itself may be fine: open it in VLC to check it.');
                            } else {
                                note('This browser could not play it: the server or the network failed, or the video or audio codec is one browsers do not play (HEVC, AC3, E-AC3, MP2, DTS). Open it in VLC to check it.');
                            }
                        }

                        if (cfg.ts) {
                            var video = document.getElementById('ts__player');
                            if (!window.mpegts || !mpegts.getFeatureList().msePlayback) {
                                note('This browser cannot play a .ts file (it lacks Media Source Extensions). Open it in VLC.');
                                return;
                            }
                            var p = mpegts.createPlayer({type: 'mpegts', isLive: false, url: cfg.url}, {enableWorker: true, lazyLoad: false});
                            p.attachMediaElement(video);
                            p.on(mpegts.Events.ERROR, failed);
                            video.addEventListener('error', failed);
                            p.load();
                            var started = p.play();
                            if (started && started.catch) {
                                started.catch(function() {});
                            }
                            // A TS file plays from the start: mpegts.js cannot seek in one.
                            video.addEventListener('seeking', function once() {
                                video.removeEventListener('seeking', once);
                                note('Seeking is not possible in a .ts file in the browser: it plays from the start. VLC can seek in it.');
                            });
                            return;
                        }

                        $(document).ready(function() {
                            var rPlayer = videojs("now__playing__player", {
                                autoplay: true,
                                fill: true,
                                liveui: true,
                                controls: true
                            });
                            rPlayer.on('error', failed);
                            rPlayer.src({
                                src: cfg.url,
                                type: cfg.mime
                            });
                        });
                    })();
                </script>
            </body>

            </html>
<?php
        } else {
            exit();
        }
    } else {
        AdminHelpers::goHome();
    }
} else {
    exit();
}
?>