<?php

/**
 * Live stream add / edit / import (Bootstrap 5) — core migration. Reached
 * full-page from the streams table ("Add" → stream, "Import" → stream?import) in
 * the new-UI shell, and as an iframe modal ("Edit" → stream?id=X&modal=1) in the
 * modal shell. Tabs: Details, Sources (the multi-URL list with reorder / provider
 * search / scan), Advanced (encode + auto-restart + adaptive-link + title-sync)
 * and Servers (the jstree load-balancer tree + on-demand / timeshift / thumbnail
 * servers). The EPG, custom-map and RTMP-push tabs are not rebuilt yet — their
 * saved values ride along as hidden inputs so an edit never wipes them. select2
 * tags for categories/bouquets; provider search is a Bootstrap modal (magnific
 * popup is not in the new-UI). Posts to post.php?action=stream via fetch; posts
 * xcModalSaved in the modal. Requires jstree (declared by the controller).
 */

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Http\RequestManager;
use XcVm\Core\Module\SourceDriverRegistry;
use XcVm\Core\Module\StreamFormRegistry;
use XcVm\Domain\Bouquet\BouquetService;
use XcVm\Domain\Epg\EpgMerge;
use XcVm\Domain\Stream\CategoryService;
use XcVm\Core\Util\LayoutRenderer;

global $db;

$rIsEdit   = isset($rStream['id']);
$rIsImport = RequestManager::has('import');
$rStreamCat = $rIsEdit ? (json_decode((string) $rStream['category_id'], true) ?: []) : [];
$rSources  = $rIsEdit ? (json_decode((string) $rStream['stream_source'], true) ?: ['']) : (RequestManager::has('url') ? [RequestManager::get('url')] : ['']);
if (!is_array($rSources) || !$rSources) {
    $rSources = [''];
}
$rAutoRestart = ($rIsEdit && !empty($rStream['auto_restart'])) ? (json_decode((string) $rStream['auto_restart'], true) ?: []) : [];
$rRestartDays = (array) ($rAutoRestart['days'] ?? []);
$rArg = static function (string $key, int $optId, string $default = '') use ($rStreamOptions, $rStreamArguments) {
    if (isset($rStreamOptions[$optId]['value'])) {
        return (string) $rStreamOptions[$optId]['value'];
    }
    return (string) ($rStreamArguments[$key]['argument_default_value'] ?? $default);
};
// Adaptive-link and title-sync need their currently-selected names for select2.
$rAdaptiveLink = $rIsEdit ? (json_decode((string) $rStream['adaptive_link'], true) ?: []) : [];
$rAdaptiveNames = [];
if ($rAdaptiveLink) {
    $db->query('SELECT `id`, `stream_display_name` FROM `streams` WHERE `id` IN (' . implode(',', array_map('intval', $rAdaptiveLink)) . ');');
    foreach ($db->get_rows() as $rRow) {
        $rAdaptiveNames[$rRow['id']] = '[' . $rRow['id'] . '] ' . $rRow['stream_display_name'];
    }
}
$rTitleSyncName = '';
if ($rIsEdit && !empty($rStream['title_sync'])) {
    [$rPid, $rSid] = array_map('intval', explode('_', (string) $rStream['title_sync']) + [0, 0]);
    $db->query('SELECT `stream_display_name` FROM `providers_streams` WHERE `provider_id` = ? AND `stream_id` = ?;', $rPid, $rSid);
    if ($db->num_rows() > 0) {
        $rTitleSyncName = '[' . $rSid . '] ' . $db->get_row()['stream_display_name'];
    }
}
$rTitle = $rIsEdit ? $rStream['stream_display_name'] : ($rIsImport ? 'Import Streams' : 'Add Stream');
?>

<?php if (!isset($_GET['modal'])): ?>
    <div class="d-flex align-items-center mb-4">
        <a href="streams" class="btn btn-icon btn-label-secondary me-3"><i class="icon-base ti tabler-arrow-left"></i></a>
        <h4 class="mb-0"><?= htmlspecialchars((string) $rTitle, ENT_QUOTES); ?></h4>
    </div>
<?php endif; ?>

<form id="stream-form" autocomplete="off" <?= $rIsImport ? ' enctype="multipart/form-data"' : ''; ?>>
    <?php if ($rIsEdit): ?>
        <input type="hidden" name="edit" value="<?= (int) $rStream['id']; ?>">
    <?php endif; ?>
    <input type="hidden" name="server_tree_data" id="server_tree_data" value="">
    <input type="hidden" name="od_tree_data" id="od_tree_data" value="">
    <input type="hidden" name="external_push" id="external_push" value="<?= $rIsEdit ? htmlspecialchars((string) $rStream['external_push'], ENT_QUOTES) : ''; ?>">
    <input type="hidden" name="bouquet_create_list" id="bouquet_create_list" value="">
    <input type="hidden" name="category_create_list" id="category_create_list" value="">

    <div class="card mb-6">
        <div class="card-header px-0 pt-2">
            <div class="nav-align-top">
                <ul class="nav nav-tabs" role="tablist">
                    <li class="nav-item"><button type="button" class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-details" role="tab"><i class="icon-base ti tabler-list-details me-1"></i><?= $language::get('details'); ?></button></li>
                    <?php if (!$rIsImport): ?>
                        <li class="nav-item"><button type="button" class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-sources" role="tab"><i class="icon-base ti tabler-arrows-up-down me-1"></i><?= $language::get('sources'); ?></button></li>
                    <?php endif; ?>
                    <li class="nav-item"><button type="button" class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-advanced" role="tab"><i class="icon-base ti tabler-adjustments me-1"></i><?= $language::get('advanced'); ?></button></li>
                    <?php if (!$rIsImport): ?>
                        <li class="nav-item"><button type="button" class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-epg" role="tab"><i class="icon-base ti tabler-device-tv me-1"></i><?= $language::get('epg'); ?></button></li>
                        <?php if (Authorization::isFullAdmin()): ?>
                        <li class="nav-item"><button type="button" class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-map" role="tab"><i class="icon-base ti tabler-map me-1"></i><?= $language::get('map'); ?></button></li>
                        <?php endif; ?>
                        <?php if (empty($rMobile)): ?>
                            <li class="nav-item"><button type="button" class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-rtmp" role="tab"><i class="icon-base ti tabler-cloud-upload me-1"></i><?= $language::get('rtmp_push'); ?></button></li>
                        <?php endif; ?>
                        <li class="nav-item"><button type="button" class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-capture" role="tab"><i class="icon-base ti tabler-device-cctv me-1"></i><?= $language::get('capture_server'); ?></button></li>
                        <?php foreach (StreamFormRegistry::tabs() as $rTabID => $rTab): ?>
                            <li class="nav-item"><button type="button" class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-module-<?= $rTabID; ?>" role="tab"><i class="icon-base ti tabler-puzzle me-1"></i><?= htmlspecialchars($rTab['label'], ENT_QUOTES); ?></button></li>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    <li class="nav-item"><button type="button" class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-server" role="tab"><i class="icon-base ti tabler-server me-1"></i><?= $language::get('servers'); ?></button></li>
                </ul>
            </div>
        </div>
        <div class="card-body">
            <div class="tab-content p-0">
                <div class="tab-pane fade show active" id="tab-details" role="tabpanel">
                    <?php if (!$rIsImport): ?>
                        <div class="mb-6">
                            <label class="form-label" for="stream_display_name"><?= $language::get('stream_name'); ?></label>
                            <input type="text" class="form-control" id="stream_display_name" name="stream_display_name" required value="<?= $rIsEdit ? htmlspecialchars((string) $rStream['stream_display_name'], ENT_QUOTES) : (RequestManager::has('title') ? htmlspecialchars((string) RequestManager::get('title'), ENT_QUOTES) : ''); ?>">
                        </div>
                        <div class="mb-6">
                            <label class="form-label" for="stream_icon"><?= $language::get('stream_logo'); ?></label>
                            <div class="input-group">
                                <input type="text" class="form-control" id="stream_icon" name="stream_icon" value="<?= $rIsEdit ? htmlspecialchars((string) $rStream['stream_icon'], ENT_QUOTES) : (RequestManager::has('icon') ? htmlspecialchars((string) RequestManager::get('icon'), ENT_QUOTES) : ''); ?>">
                                <button type="button" class="btn btn-label-secondary" id="icon-preview"><i class="icon-base ti tabler-eye"></i></button>
                            </div>
                            <div class="mt-2"><img id="icon-img" src="" alt="" style="max-height:80px" hidden></div>
                        </div>
                    <?php else: ?>
                        <div class="mb-6">
                            <label class="form-label" for="m3u_file"><?= $language::get('m3u'); ?></label>
                            <input type="file" class="form-control" id="m3u_file" name="m3u_file">
                        </div>
                    <?php endif; ?>
                    <div class="mb-6">
                        <label class="form-label" for="category_id"><?= $language::get('categories'); ?></label>
                        <select name="category_id[]" id="category_id" class="form-select" multiple>
                            <?php foreach (CategoryService::getAllByType('live') as $rCategory): ?>
                                <option value="<?= (int) $rCategory['id']; ?>" <?= in_array((int) $rCategory['id'], array_map('intval', $rStreamCat), true) ? 'selected' : ''; ?>><?= htmlspecialchars((string) $rCategory['category_name'], ENT_QUOTES); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-6">
                        <label class="form-label" for="bouquets"><?= $language::get('bouquets'); ?></label>
                        <select name="bouquets[]" id="bouquets" class="form-select" multiple>
                            <?php foreach (BouquetService::getAllSimple() as $rBouquet): ?>
                                <option value="<?= (int) $rBouquet['id']; ?>" <?= ($rIsEdit && in_array((int) $rStream['id'], array_map('intval', json_decode((string) $rBouquet['bouquet_channels'], true) ?: []), true)) ? 'selected' : ''; ?>><?= htmlspecialchars((string) $rBouquet['bouquet_name'], ENT_QUOTES); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="notes"><?= $language::get('notes'); ?></label>
                        <textarea id="notes" name="notes" class="form-control" rows="3"><?= $rIsEdit ? htmlspecialchars((string) $rStream['notes'], ENT_QUOTES) : ''; ?></textarea>
                    </div>
                </div>

                <?php if (!$rIsImport): ?>
                    <div class="tab-pane fade" id="tab-sources" role="tabpanel">
                        <style>
                            /* The source each server is using (source_onair): a green input and a mark under it. */
                            #sources-list .src-onair:empty { display: none; }
                            #sources-list .src-onair { display: flex; flex-wrap: wrap; gap: .35rem; margin-top: .3rem; }
                            #sources-list .src-onair .badge { display: inline-flex; align-items: center; gap: .35rem; font-weight: 600; }
                            #sources-list .src-onair .dot { width: .5rem; height: .5rem; border-radius: 50%; background: currentColor; }
                            #sources-list .src-live .src-input { border-color: var(--bs-success); background-color: rgba(var(--bs-success-rgb), .07); }
                            #sources-list .src-starting .src-input { border-color: var(--bs-warning); }
                            #sources-list .src-problem:not(:empty) { display: block; }
                        </style>
                        <div id="sources-mixed" class="alert alert-warning d-flex flex-wrap align-items-center gap-2 py-2" hidden><span class="flex-grow-1"></span><button type="button" class="btn btn-sm btn-warning"><?= htmlspecialchars((string) ($language::get('source_mixed_fix') ?: 'Make them all golive://'), ENT_QUOTES); ?></button></div>
                        <div id="sources-list">
                            <?php foreach ($rSources as $rSource): ?>
                                <div class="source-row mb-2">
                                    <div class="input-group">
                                        <button class="btn btn-label-secondary btn-src-up" type="button"><i class="icon-base ti tabler-chevron-up"></i></button>
                                        <button class="btn btn-label-secondary btn-src-down" type="button"><i class="icon-base ti tabler-chevron-down"></i></button>
                                        <input type="text" name="stream_source[]" class="form-control src-input" value="<?= htmlspecialchars((string) $rSource, ENT_QUOTES); ?>">
                                        <button class="btn btn-label-info btn-src-check" type="button" title="<?= htmlspecialchars((string) ($language::get('check_source') ?: 'Check this source: codecs and a picture of what it shows'), ENT_QUOTES); ?>"><i class="icon-base ti tabler-eye"></i></button>
                                        <button class="btn btn-label-danger btn-src-remove" type="button"><i class="icon-base ti tabler-x"></i></button>
                                    </div>
                                    <div class="src-onair"></div>
                                    <div class="src-problem invalid-feedback"></div>
                                    <div class="src-info small text-body-secondary mt-1"></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="d-flex gap-2 mt-3">
                            <button type="button" class="btn btn-label-primary" id="add-source"><i class="icon-base ti tabler-plus me-1"></i><?= $language::get('add_row'); ?></button>
                            <?php if (empty($rMobile)): ?>
                                <button type="button" class="btn btn-label-primary" id="provider-streams"><?= $language::get('providers'); ?></button>
                                <button type="button" class="btn btn-label-info" id="scan-sources"><?= $language::get('scan_sources'); ?></button>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="tab-pane fade" id="tab-advanced" role="tabpanel">
                    <div class="row g-3 mb-6">
                        <div class="col-md-6">
                            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="gen_timestamps" name="gen_timestamps" value="1" <?= (!$rIsEdit || ($rStream['gen_timestamps'] ?? 0) == 1) ? 'checked' : ''; ?>><label class="form-check-label" for="gen_timestamps">Generate PTS</label></div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="read_native" name="read_native" value="1" <?= ($rIsEdit && ($rStream['read_native'] ?? 0) == 1) ? 'checked' : ''; ?>><label class="form-check-label" for="read_native">Native Frames</label></div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="stream_all" name="stream_all" value="1" <?= ($rIsEdit && ($rStream['stream_all'] ?? 0) == 1) ? 'checked' : ''; ?>><label class="form-check-label" for="stream_all">Stream All Codecs</label></div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="allow_record" name="allow_record" value="1" <?= (!$rIsEdit || ($rStream['allow_record'] ?? 0) == 1) ? 'checked' : ''; ?>><label class="form-check-label" for="allow_record"><?= $language::get('allow_recording'); ?></label></div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="direct_source" name="direct_source" value="1" <?= ($rIsEdit && ($rStream['direct_source'] ?? 0) == 1) ? 'checked' : ''; ?>><label class="form-check-label" for="direct_source">Direct Source</label></div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="direct_proxy" name="direct_proxy" value="1" <?= ($rIsEdit && ($rStream['direct_proxy'] ?? 0) == 1) ? 'checked' : ''; ?>><label class="form-check-label" for="direct_proxy">Direct Stream</label></div>
                        </div>
                        <?php if ($rIsImport): ?>
                            <div class="col-md-6">
                                <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="add_source_as_backup" name="add_source_as_backup" value="1"><label class="form-check-label" for="add_source_as_backup"><?= $language::get('add_source_as_backup'); ?> <i class="icon-base ti tabler-help-circle text-muted" title="<?= $language::get('if_an_identical_stream_name_tooltip'); ?>"></i></label></div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="update_existing" name="update_existing" value="1"><label class="form-check-label" for="update_existing"><?= $language::get('update_existing'); ?> <i class="icon-base ti tabler-help-circle text-muted" title="<?= $language::get('if_the_source_exists_overwrite_tooltip'); ?>"></i></label></div>
                            </div>
                        <?php endif; ?>
                        <div class="col-md-6">
                            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="force_ffmpeg" name="force_ffmpeg" value="1" <?= ($rIsEdit && ($rStream['force_ffmpeg'] ?? 0) == 1) ? 'checked' : ''; ?>><label class="form-check-label" for="force_ffmpeg"><?= $language::get('always_use_ffmpeg'); ?> <i class="icon-base ti tabler-help-circle text-muted" title="<?= $language::get('always_use_ffmpeg_tooltip'); ?>"></i></label></div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="fps_restart" name="fps_restart" value="1" <?= ($rIsEdit && ($rStream['fps_restart'] ?? 0) == 1) ? 'checked' : ''; ?>><label class="form-check-label" for="fps_restart">Restart on FPS Drop</label></div>
                        </div>
                        <div class="col-md-6"><label class="form-label" for="fps_threshold">FPS Threshold %</label><input type="text" inputmode="numeric" class="form-control" id="fps_threshold" name="fps_threshold" value="<?= $rIsEdit ? htmlspecialchars((string) $rStream['fps_threshold'], ENT_QUOTES) : '90'; ?>"></div>
                    </div>
                    <div class="mb-6"><label class="form-label" for="custom_sid">Custom Channel SID</label><input type="text" class="form-control" id="custom_sid" name="custom_sid" value="<?= $rIsEdit ? htmlspecialchars((string) $rStream['custom_sid'], ENT_QUOTES) : ''; ?>"></div>
                    <?php if (Authorization::isFullAdmin()): ?>
                    <div class="mb-6"><label class="form-label" for="custom_ffmpeg"><?= $language::get('custom_ffmpeg_command'); ?></label><input type="text" class="form-control" id="custom_ffmpeg" name="custom_ffmpeg" placeholder="-i {STREAM_SOURCE} -c:v libx264 -c:a aac" value="<?= $rIsEdit ? htmlspecialchars((string) $rStream['custom_ffmpeg'], ENT_QUOTES) : ''; ?>"></div>
                    <?php endif; ?>
                    <div class="row mb-6">
                        <div class="col-md-6"><label class="form-label" for="probesize_ondemand">On Demand Probesize</label><input type="text" inputmode="numeric" class="form-control" id="probesize_ondemand" name="probesize_ondemand" value="<?= $rIsEdit ? htmlspecialchars((string) $rStream['probesize_ondemand'], ENT_QUOTES) : htmlspecialchars((string) ($rSettings['probesize_ondemand'] ?? ''), ENT_QUOTES); ?>"></div>
                        <div class="col-md-6"><label class="form-label" for="delay_minutes">Minute Delay</label><input type="text" inputmode="numeric" class="form-control" id="delay_minutes" name="delay_minutes" value="<?= $rIsEdit ? htmlspecialchars((string) $rStream['delay_minutes'], ENT_QUOTES) : '0'; ?>"></div>
                    </div>
                    <div class="row mb-6">
                        <div class="col-md-6"><label class="form-label" for="user_agent"><?= $language::get('user_agent'); ?></label><input type="text" class="form-control" id="user_agent" name="user_agent" value="<?= htmlspecialchars($rArg('user_agent', 1), ENT_QUOTES); ?>"></div>
                        <div class="col-md-6"><label class="form-label" for="http_proxy">HTTP Proxy</label><input type="text" class="form-control" id="http_proxy" name="http_proxy" value="<?= htmlspecialchars($rArg('proxy', 2), ENT_QUOTES); ?>"></div>
                    </div>
                    <div class="row mb-6">
                        <div class="col-md-6"><label class="form-label" for="cookie">Cookie</label><input type="text" class="form-control" id="cookie" name="cookie" value="<?= htmlspecialchars($rArg('cookie', 17), ENT_QUOTES); ?>"></div>
                        <div class="col-md-6"><label class="form-label" for="headers">Headers</label><input type="text" class="form-control" id="headers" name="headers" value="<?= htmlspecialchars($rArg('headers', 19), ENT_QUOTES); ?>"></div>
                    </div>
                    <div class="row g-3 mb-6">
                        <div class="col-md-6">
                            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="skip_ffprobe" name="skip_ffprobe" value="1" <?= (isset($rStreamOptions[21]) && $rStreamOptions[21]['value'] == 1) ? 'checked' : ''; ?>><label class="form-check-label" for="skip_ffprobe">Skip FFProbe</label></div>
                        </div>
                        <div class="col-md-6"><label class="form-label" for="force_input_acodec">Force Input Audio Codec</label><input type="text" class="form-control" id="force_input_acodec" name="force_input_acodec" placeholder="<?= $language::get('eg_aac_ac3'); ?>" value="<?= isset($rStreamOptions[20]) ? htmlspecialchars((string) $rStreamOptions[20]['value'], ENT_QUOTES) : ''; ?>"></div>
                    </div>
                    <div class="mb-6"><label class="form-label" for="max_height"><?= $language::get('max_resolution'); ?></label><input type="number" min="0" step="1" class="form-control" id="max_height" name="max_height" placeholder="720" value="<?= isset($rStreamOptions[22]) ? htmlspecialchars((string) $rStreamOptions[22]['value'], ENT_QUOTES) : ''; ?>">
                        <div class="form-text"><?= $language::get('max_resolution_info'); ?></div>
                    </div>
                    <div class="mb-6">
                        <label class="form-label" for="transcode_profile_id">Transcoding Profile</label>
                        <select name="transcode_profile_id" id="transcode_profile_id" class="form-select">
                            <option value="0" <?= ($rIsEdit && (int) $rStream['transcode_profile_id'] === 0) ? 'selected' : ''; ?>><?= $language::get('transcoding_disabled'); ?></option>
                            <?php foreach ($rTranscodeProfiles as $rProfile): ?>
                                <option value="<?= (int) $rProfile['profile_id']; ?>" <?= ($rIsEdit && (int) $rStream['transcode_profile_id'] === (int) $rProfile['profile_id']) ? 'selected' : ''; ?>><?= htmlspecialchars((string) $rProfile['profile_name'], ENT_QUOTES); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="row mb-6">
                        <div class="col-md-8"><label class="form-label" for="days_to_restart"><?= $language::get('auto_restart_label'); ?></label>
                            <select id="days_to_restart" name="days_to_restart[]" class="form-select" multiple>
                                <?php foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'] as $rDay): ?>
                                    <option value="<?= $rDay; ?>" <?= in_array($rDay, $rRestartDays, true) ? 'selected' : ''; ?>><?= $rDay; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4"><label class="form-label" for="time_to_restart"><?= $language::get('time_to_restart'); ?></label><input id="time_to_restart" name="time_to_restart" type="text" class="form-control" value="<?= htmlspecialchars((string) ($rAutoRestart['at'] ?? '06:00'), ENT_QUOTES); ?>"></div>
                    </div>
                    <div class="mb-6">
                        <label class="form-label" for="adaptive_link">Adaptive Link</label>
                        <select name="adaptive_link[]" id="adaptive_link" class="form-select" multiple>
                            <?php foreach ($rAdaptiveLink as $rAid): ?>
                                <option value="<?= (int) $rAid; ?>" selected><?= htmlspecialchars((string) ($rAdaptiveNames[$rAid] ?? $rAid), ENT_QUOTES); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="title_sync">Sync Title</label>
                        <div class="input-group">
                            <select id="title_sync" name="title_sync" class="form-select">
                                <?php if ($rTitleSyncName !== ''): ?>
                                    <option value="<?= htmlspecialchars((string) $rStream['title_sync'], ENT_QUOTES); ?>" selected><?= htmlspecialchars((string) $rTitleSyncName, ENT_QUOTES); ?></option>
                                <?php endif; ?>
                            </select>
                            <button type="button" class="btn btn-label-warning" id="clear-title"><?= $language::get('clear'); ?></button>
                        </div>
                    </div>
                </div>

                <?php if (!$rIsImport): ?>
                    <?php
                    $rSelEpgId   = $rIsEdit ? (int) $rStream['epg_id'] : 0;
                    $rSelectedPicks = json_decode((string) ($rStream['epg_bindings'] ?? ''), true) ?: [];
                    $rPickActive = !empty($rSelectedPicks);
                    if (!$rSelectedPicks && $rSelEpgId && !empty($rEPGSources[$rSelEpgId]['epg_file']) && !empty($rStream['channel_id'])) {
                        $rSelectedPicks = [['source' => $rSelEpgId, 'channel' => (string) $rStream['channel_id'], 'lang' => (string) $rStream['epg_lang']]];
                    }
                    foreach ($rSelectedPicks as &$rPick) {
                        $rPickSource = $rEPGSources[$rPick['source']] ?? [];
                        $rPickData = json_decode((string) ($rPickSource['data'] ?? ''), true) ?: [];
                        $rPick['name'] = $rPickData[$rPick['channel']]['display_name'] ?? $rPick['channel'];
                        $rPick['source_name'] = $rPickSource['epg_name'] ?? (string) $rPick['source'];
                    }
                    unset($rPick);
                    $rPickInputs = array_filter($rEPGSources, static fn($s) => !empty($s['epg_file']) && empty($s['merge_config']));
                    $rSelChannel = $rIsEdit ? (string) $rStream['channel_id'] : '';
                    $rSelLang    = $rIsEdit ? (string) $rStream['epg_lang'] : '';
                    $rEpgData    = ($rSelEpgId && isset($rEPGSources[$rSelEpgId])) ? (json_decode((string) $rEPGSources[$rSelEpgId]['data'], true) ?: []) : [];
                    ?>
                    <div class="tab-pane fade" id="tab-epg" role="tabpanel">
                        <ul class="nav nav-pills mb-4" role="tablist">
                            <li class="nav-item"><button type="button" class="nav-link <?= !$rIsEdit || $rPickActive ? 'active' : ''; ?>" data-bs-toggle="tab" data-bs-target="#epg-quick" role="tab"><?= $language::get('search_epg'); ?></button></li>
                            <li class="nav-item"><button type="button" class="nav-link <?= $rIsEdit && !$rPickActive ? 'active' : ''; ?>" data-bs-toggle="tab" data-bs-target="#epg-xmltv" role="tab"><?= $language::get('xmltv_epg'); ?></button></li>
                        </ul>
                        <div class="tab-content p-0">
                            <div class="tab-pane fade <?= !$rIsEdit || $rPickActive ? 'show active' : ''; ?>" id="epg-quick" role="tabpanel">
                                <input type="hidden" id="epg-pick-enabled" name="epg_pick_enabled" value="<?= $rPickActive ? '1' : '0'; ?>">
                                <input type="hidden" id="epg-picks" name="epg_picks" value="">
                                <p><?= $language::get('epg_pick_help'); ?></p>
                                <h6><?= $language::get('epg_pick_selected'); ?></h6>
                                <div id="epg-pick-list" class="mb-4"></div>
                                <button type="button" class="btn btn-label-secondary mb-4" id="epg-pick-clear"><?= $language::get('epg_pick_clear'); ?></button>
                                <div class="row g-3 mb-4">
                                    <div class="col-md-8"><label class="form-label" for="quick_search"><?= $language::get('search_epg'); ?></label><input type="search" id="quick_search" class="form-control" value="<?= $rIsEdit ? htmlspecialchars((string) $rStream['stream_display_name'], ENT_QUOTES) : ''; ?>"></div>
                                    <div class="col-md-4"><label class="form-label" for="epg-pick-source"><?= $language::get('epg_source'); ?></label><select id="epg-pick-source" class="form-select"><option value="0"><?= $language::get('epg_pick_all_sources'); ?></option><?php foreach ($rPickInputs as $rInput): ?><option value="<?= (int) $rInput['id']; ?>"><?= htmlspecialchars((string) $rInput['epg_name'], ENT_QUOTES); ?></option><?php endforeach; ?></select></div>
                                </div>
                                <div id="epg-search-results" aria-live="polite"></div>
                            </div>
                            <div class="tab-pane fade <?= $rIsEdit && !$rPickActive ? 'show active' : ''; ?>" id="epg-xmltv" role="tabpanel">
                                <div class="mb-6">
                                    <label class="form-label" for="epg_id"><?= $language::get('epg_source'); ?></label>
                                    <select name="epg_id" id="epg_id" class="form-select">
                                        <option value="0" <?= $rSelEpgId === 0 ? 'selected' : ''; ?>><?= $language::get('no_epg'); ?></option>
                                        <?php foreach ($rEPGSources as $rEPG): if (!empty(EpgMerge::config($rEPG)['selection'])) continue; ?>
                                            <option value="<?= (int) $rEPG['id']; ?>" <?= $rSelEpgId === (int) $rEPG['id'] ? 'selected' : ''; ?>><?= htmlspecialchars((string) $rEPG['epg_name'], ENT_QUOTES); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="mb-6">
                                    <label class="form-label" for="channel_id"><?= $language::get('epg_channel_id'); ?></label>
                                    <select name="channel_id" id="channel_id" class="form-select">
                                        <?php foreach ($rEpgData as $rChId => $rEpgChannel): ?>
                                            <option value="<?= htmlspecialchars((string) $rChId, ENT_QUOTES); ?>" <?= ((string) $rChId === $rSelChannel) ? 'selected' : ''; ?>><?= htmlspecialchars((string) ($rEpgChannel['display_name'] ?? $rChId), ENT_QUOTES); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="row mb-6">
                                    <div class="col-md-8">
                                        <label class="form-label" for="epg_lang"><?= $language::get('epg_language'); ?></label>
                                        <select name="epg_lang" id="epg_lang" class="form-select">
                                            <?php foreach ((array) ($rEpgData[$rSelChannel]['langs'] ?? []) as $rLang): ?>
                                                <option value="<?= htmlspecialchars((string) $rLang, ENT_QUOTES); ?>" <?= ((string) $rLang === $rSelLang) ? 'selected' : ''; ?>><?= htmlspecialchars((string) $rLang, ENT_QUOTES); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label" for="epg_offset"><?= $language::get('minute_offset'); ?></label>
                                        <input type="text" inputmode="numeric" class="form-control" id="epg_offset" name="epg_offset" value="<?= $rIsEdit ? (int) $rStream['epg_offset'] : 0; ?>">
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <?php if (Authorization::isFullAdmin()): ?>
                    <div class="tab-pane fade" id="tab-map" role="tabpanel">
                        <div class="alert alert-info" role="alert"><?= $language::get('custom_map_info'); ?></div>
                        <div>
                            <label class="form-label" for="custom_map"><?= $language::get('custom_map'); ?></label>
                            <div class="d-flex gap-2">
                                <input type="text" class="form-control" id="custom_map" name="custom_map" value="<?= $rIsEdit ? htmlspecialchars((string) $rStream['custom_map'], ENT_QUOTES) : ''; ?>">
                                <button type="button" class="btn btn-label-info text-nowrap" id="scan-map"><?= $language::get('scan_source'); ?></button>
                                <button type="button" class="btn btn-label-secondary" id="clear-map"><?= $language::get('clear'); ?></button>
                            </div>
                            <div class="form-text"><?= $language::get('custom_map_scan_info'); ?></div>
                            <div id="map-result" class="mt-3"></div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if (empty($rMobile)): ?>
                        <div class="tab-pane fade" id="tab-rtmp" role="tabpanel">
                            <div class="form-check form-switch mb-4">
                                <input class="form-check-input" type="checkbox" id="rtmp_output" name="rtmp_output" value="1" <?= ($rIsEdit && (int) $rStream['rtmp_output'] === 1) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="rtmp_output"><?= $language::get('output_rtmp'); ?></label>
                            </div>
                            <div class="alert alert-info" role="alert"><?= $language::get('rtmp_push_info'); ?></div>
                            <div class="card-datatable table-responsive mb-3">
                                <table id="datatable-rtmp" class="table">
                                    <thead>
                                        <tr>
                                            <th><?= $language::get('push_from'); ?></th>
                                            <th><?= $language::get('rtmp_url'); ?></th>
                                            <th class="text-center"><?= $language::get('actions'); ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php
                                        $rRTMPPush = $rIsEdit ? (json_decode((string) $rStream['external_push'], true) ?: []) : [];
                                        if (!$rRTMPPush) {
                                            $rRTMPPush = ['' => ['']];
                                        }
                                        foreach ($rRTMPPush as $rPushServerID => $rPushSources):
                                            foreach ((array) $rPushSources as $rPushSource): ?>
                                                <tr class="rtmp-row">
                                                    <td class="rtmp-server">
                                                        <select class="form-select rtmp-server-select">
                                                            <?php foreach ($rServers as $rServer): ?>
                                                                <option value="<?= (int) $rServer['id']; ?>" <?= ((string) $rPushServerID === (string) $rServer['id']) ? 'selected' : ''; ?>><?= htmlspecialchars((string) $rServer['server_name'], ENT_QUOTES); ?></option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                    </td>
                                                    <td><input type="text" class="form-control rtmp-url-input" value="<?= htmlspecialchars((string) $rPushSource, ENT_QUOTES); ?>"></td>
                                                    <td class="text-center"><button type="button" class="btn btn-label-danger btn-rtmp-remove"><i class="icon-base ti tabler-x"></i></button></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <button type="button" class="btn btn-label-info" id="add-rtmp"><i class="icon-base ti tabler-plus me-1"></i><?= $language::get('add_rtmp_url'); ?></button>
                        </div>
                    <?php endif; ?>

                    <div class="tab-pane fade" id="tab-capture" role="tabpanel">
                        <div>
                            <label class="form-label" for="capture_server_id"><?= $language::get('capture_server'); ?></label>
                            <select name="capture_server_id" id="capture_server_id" class="form-select">
                                <option value="0" <?= (!$rIsEdit || (int) ($rStream['capture_server_id'] ?? 0) === 0) ? 'selected' : ''; ?>><?= $language::get('disabled'); ?></option>
                                <?php foreach ($rServers as $rServer): ?>
                                    <option value="<?= (int) $rServer['id']; ?>" <?= ($rIsEdit && (int) ($rStream['capture_server_id'] ?? 0) === (int) $rServer['id']) ? 'selected' : ''; ?>><?= htmlspecialchars((string) $rServer['server_name'], ENT_QUOTES); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (!$rIsImport): ?>
                    <?php foreach (StreamFormRegistry::tabs() as $rTabID => $rTab): ?>
                        <div class="tab-pane fade" id="tab-module-<?= $rTabID; ?>" role="tabpanel"><?= ($rTab['render'])($rStream ?? null, $rIsEdit ? 'edit' : 'add'); ?></div>
                    <?php endforeach; ?>
                <?php endif; ?>

                <div class="tab-pane fade" id="tab-server" role="tabpanel">
                    <div class="mb-6">
                        <label class="form-label"><?= $language::get('server_tree'); ?></label>
                        <div id="server_tree" class="border rounded p-2"></div>
                    </div>
                    <div class="row mb-6">
                        <div class="col-md-6"><label class="form-label" for="on_demand"><?= $language::get('on_demand_servers'); ?></label>
                            <select name="on_demand[]" id="on_demand" class="form-select" multiple>
                                <?php foreach ($rServers as $rServer): ?>
                                    <option value="<?= (int) $rServer['id']; ?>" <?= in_array((int) $rServer['id'], array_map('intval', $rOnDemand), true) ? 'selected' : ''; ?>><?= htmlspecialchars((string) $rServer['server_name'], ENT_QUOTES); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6"><label class="form-label" for="llod">Low Latency On-Demand</label>
                            <select name="llod" id="llod" class="form-select">
                                <?php foreach (['Disabled', 'LLOD v2 - FFMPEG', 'LLOD v3 - PHP'] as $rVal => $rText): ?>
                                    <option value="<?= $rVal; ?>" <?= ($rIsEdit && (int) $rStream['llod'] === $rVal) ? 'selected' : ''; ?>><?= $rText; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="row mb-6">
                        <div class="col-md-6"><label class="form-label" for="tv_archive_server_id"><?= $language::get('timeshift_server'); ?></label>
                            <select name="tv_archive_server_id" id="tv_archive_server_id" class="form-select">
                                <option value="0"><?= $language::get('disabled'); ?></option>
                                <?php foreach ($rServers as $rServer): ?>
                                    <option value="<?= (int) $rServer['id']; ?>" <?= ($rIsEdit && (int) $rStream['tv_archive_server_id'] === (int) $rServer['id']) ? 'selected' : ''; ?>><?= htmlspecialchars((string) $rServer['server_name'], ENT_QUOTES); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6"><label class="form-label" for="tv_archive_duration"><?= $language::get('timeshift_days'); ?></label><input type="text" inputmode="numeric" class="form-control" id="tv_archive_duration" name="tv_archive_duration" value="<?= $rIsEdit ? htmlspecialchars((string) $rStream['tv_archive_duration'], ENT_QUOTES) : '0'; ?>"></div>
                    </div>
                    <div class="row mb-6">
                        <div class="col-md-6"><label class="form-label" for="vframes_server_id"><?= $language::get('thumbnail_server'); ?></label>
                            <select name="vframes_server_id" id="vframes_server_id" class="form-select">
                                <option value="0"><?= $language::get('disabled'); ?></option>
                                <?php foreach ($rServers as $rServer): ?>
                                    <option value="<?= (int) $rServer['id']; ?>" <?= ($rIsEdit && (int) $rStream['vframes_server_id'] === (int) $rServer['id']) ? 'selected' : ''; ?>><?= htmlspecialchars((string) $rServer['server_name'], ENT_QUOTES); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" id="restart_on_edit" name="restart_on_edit" value="1">
                        <label class="form-check-label" for="restart_on_edit"><?= $rIsEdit ? 'Restart on Edit' : 'Start Stream Now'; ?></label>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="d-flex justify-content-end mb-6">
        <button type="submit" class="btn btn-primary" id="stream-submit"><?= $language::get('save') ?: 'Save'; ?></button>
    </div>
</form>

<!-- Provider search modal -->
<div class="modal fade" id="providerModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title mb-0"><?= $language::get('provider_streams'); ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted small mb-2"><?= $language::get('provider_streams_help'); ?></p>
                <div class="card-datatable table-responsive">
                    <table id="datatable-provider-streams" class="table table-hover align-middle">
                        <thead>
                            <tr>
                                <th class="text-center"><?= $language::get('icon'); ?></th>
                                <th><?= $language::get('stream_name'); ?></th>
                                <th><?= $language::get('provider'); ?></th>
                                <th class="text-center"><?= $language::get('actions'); ?></th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- EPG picon prompt modal -->
<div class="modal fade" id="epgPicon" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title mb-0"><?= $language::get('use_icon'); ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center">
                <p><?= $language::get('epg_picon_prompt'); ?></p>
                <img id="epg-picon" src="" alt="" style="max-height:96px">
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal"><?= $language::get('cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="epg_picon_save"><?= $language::get('use_icon'); ?></button>
            </div>
        </div>
    </div>
</div>

<?php
LayoutRenderer::renderFooter('admin');
?>
<script>
    (function() {
        var $ = window.jQuery;
        if (!$) {
            return;
        }
        var errText = <?= json_encode($language::get('error_occured')); ?>;
        var isImport = <?= $rIsImport ? 'true' : 'false'; ?>;

        function esc(s) {
            return $('<div>').text(s == null ? '' : s).html().replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }
        // Render the legacy probe HTML table (mdi icons, not in the new-UI) as clean
        // Bootstrap badges with Tabler icons: dims / video codec / audio codec / fps
        // / container compatibility.
        function probeBadge(color, icon, text) {
            return '<span class="badge bg-label-' + color + ' me-1 mb-1"><i class="icon-base ti ' + icon + ' me-1"></i>' + esc(text) + '</span>';
        }

        function renderProbe(html) {
            var rows = $('<div>').html(html).find('tr');
            if (rows.length < 2) {
                return '<span class="badge bg-label-danger"><i class="icon-base ti tabler-alert-triangle me-1"></i>Probe failed</span>';
            }
            var v = rows.eq(1).find('td').map(function() {
                return $(this).text().replace(/ /g, ' ').trim();
            }).get();
            var contIcon = rows.eq(0).find('td').last().find('i').attr('class') || '';
            var mpegts = contIcon.indexOf('check') !== -1;
            var out = '';
            if (v[0]) {
                out += probeBadge('secondary', 'tabler-aspect-ratio', v[0]);
            }
            if (v[1]) {
                out += probeBadge('primary', 'tabler-video', v[1]);
            }
            if (v[2]) {
                out += probeBadge('info', 'tabler-volume', v[2]);
            }
            if (v[3]) {
                out += probeBadge('secondary', 'tabler-gauge', v[3]);
            }
            out += '<span class="badge ' + (mpegts ? 'bg-label-success' : 'bg-label-warning') + ' me-1 mb-1"><i class="icon-base ti ' + (mpegts ? 'tabler-circle-check' : 'tabler-alert-triangle') + ' me-1"></i>' + (mpegts ? 'MPEG-TS' : 'Not MPEG-TS') + '</span>';
            return '<div class="d-flex flex-wrap">' + out + '</div>';
        }

        function collectNew(sel) {
            var vals = $(sel).val() || [],
                nw = [];
            vals.forEach(function(v) {
                if (!/^\d+$/.test(v)) {
                    nw.push(v);
                }
            });
            return JSON.stringify(nw);
        }

        // ---- select2 ----
        $('#category_id, #bouquets').select2({
            width: '100%',
            tags: true,
            dropdownParent: $('#tab-details')
        });
        $('#transcode_profile_id, #days_to_restart, #on_demand, #llod, #tv_archive_server_id, #vframes_server_id').select2({
            width: '100%',
            dropdownParent: $('#stream-form')
        });

        function select2Ajax(sel, action, ph) {
            $(sel).select2({
                width: '100%',
                placeholder: ph,
                allowClear: true,
                dropdownParent: $('#tab-advanced'),
                ajax: {
                    url: './api',
                    dataType: 'json',
                    cache: true,
                    data: function(params) {
                        return {
                            search: params.term,
                            action: action,
                            page: params.page
                        };
                    },
                    processResults: function(data, params) {
                        params.page = params.page || 1;
                        return {
                            results: data.items,
                            pagination: {
                                more: (params.page * 100) < data.total_count
                            }
                        };
                    }
                }
            });
        }
        select2Ajax('#adaptive_link', 'adaptivelist', 'Search for a stream...');
        select2Ajax('#title_sync', 'titlesync', 'Search for a stream...');
        document.getElementById('clear-title').addEventListener('click', function() {
            $('#title_sync').val('').trigger('change');
        });



        function updateManualEpgState() {
            var picks = document.getElementById('epg-pick-enabled');
            var disabled = !!(picks && picks.value === '1');
            document.querySelectorAll('#epg-xmltv input, #epg-xmltv select').forEach(function(field) { field.disabled = disabled; });
        }
        var pickFlag = document.getElementById('epg-pick-enabled');
        if (pickFlag) {
            var pickedEntries = <?= json_encode($rSelectedPicks ?? [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            var pickList = document.getElementById('epg-pick-list');
            var pickResults = document.getElementById('epg-search-results');
            var pickSearch = document.getElementById('quick_search');
            var pickSource = document.getElementById('epg-pick-source');
            var pickTimer, pickRequest, pickSequence = 0;
            var pickLabels = <?= json_encode(['add' => $language::get('epg_pick_add'), 'remove' => $language::get('delete'), 'up' => $language::get('epg_pick_up'), 'down' => $language::get('epg_pick_down'), 'empty' => $language::get('epg_pick_empty'), 'more' => $language::get('epg_pick_more'), 'limit' => $language::get('epg_pick_limit')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            function activatePicks() {
                pickFlag.value = pickedEntries.length ? '1' : '0';
                if (!pickedEntries.length && <?= !empty($rPickActive) ? 'true' : 'false'; ?>) $('#epg_id').val('0').trigger('change');
                updateManualEpgState();
                renderPicks();
            }
            function smallButton(text, label, action) {
                var button = document.createElement('button');
                button.type = 'button'; button.className = 'btn btn-sm btn-label-secondary';
                button.textContent = text; button.setAttribute('aria-label', label); button.title = label;
                button.addEventListener('click', action); return button;
            }
            function renderPicks() {
                document.getElementById('epg-picks').value = JSON.stringify(pickedEntries.map(function(entry) { return { source: Number(entry.source), channel: entry.channel, lang: entry.lang || '' }; }));
                pickList.textContent = '';
                if (!pickedEntries.length) pickList.textContent = pickLabels.empty;
                pickedEntries.forEach(function(entry, index) {
                    var row = document.createElement('div'); row.className = 'd-flex align-items-center gap-2 border rounded p-3 mb-2';
                    var title = document.createElement('div'); title.className = 'flex-grow-1';
                    title.textContent = (index + 1) + '. ' + (entry.name || entry.channel) + ' — ' + (entry.source_name || entry.source) + ' (' + entry.channel + ')';
                    row.appendChild(title);
                    var up = smallButton('↑', pickLabels.up, function() { if (index) { var previous = pickedEntries[index - 1]; pickedEntries[index - 1] = entry; pickedEntries[index] = previous; activatePicks(); } });
                    up.disabled = index === 0; row.appendChild(up);
                    var down = smallButton('↓', pickLabels.down, function() { if (index + 1 < pickedEntries.length) { var next = pickedEntries[index + 1]; pickedEntries[index + 1] = entry; pickedEntries[index] = next; activatePicks(); } });
                    down.disabled = index + 1 === pickedEntries.length; row.appendChild(down);
                    row.appendChild(smallButton('×', pickLabels.remove, function() { pickedEntries.splice(index, 1); activatePicks(); }));
                    pickList.appendChild(row);
                });
                pickResults.querySelectorAll('button[data-pick-key]').forEach(function(button) { button.disabled = pickedEntries.some(function(entry) { return button.dataset.pickKey === entry.source + ':' + entry.channel; }); });
            }
            function searchPicks() {
                clearTimeout(pickTimer); var sequence = ++pickSequence;
                if (pickRequest) pickRequest.abort();
                var search = pickSearch.value.trim(); pickResults.textContent = '';
                if (!search) return;
                pickTimer = setTimeout(function() {
                    pickRequest = $.ajax({ url: './api', dataType: 'json', data: { action: 'epg_search', search: search, source: pickSource.value } })
                        .done(function(data) {
                            if (sequence !== pickSequence) return;
                            pickResults.textContent = '';
                            if (!data.result) { pickResults.textContent = errText; return; }
                            if (!data.items.length) pickResults.textContent = pickLabels.empty;
                            data.items.forEach(function(entry) {
                                var row = document.createElement('div'); row.className = 'd-flex align-items-center gap-2 border-bottom py-3';
                                var title = document.createElement('div'); title.className = 'flex-grow-1';
                                title.textContent = entry.name + (entry.country ? ' [' + entry.country.toUpperCase() + ']' : '') + ' — ' + entry.source_name + ' (' + entry.channel + ')'; row.appendChild(title);
                                var add = smallButton('+', pickLabels.add, function() {
                                    if (pickedEntries.length >= 20) { xcToast(pickLabels.limit, 'error'); return; }
                                    if (!pickedEntries.some(function(item) { return Number(item.source) === Number(entry.source) && item.channel === entry.channel; })) { pickedEntries.push(entry); var channelName = document.getElementById('stream_display_name'); if (channelName && !channelName.value.trim()) channelName.value = entry.name; activatePicks(); }
                                });
                                add.className = 'btn btn-sm btn-primary'; add.dataset.pickKey = entry.source + ':' + entry.channel;
                                row.appendChild(add); pickResults.appendChild(row);
                            });
                            if (data.more) { var more = document.createElement('p'); more.className = 'text-body-secondary mt-3'; more.textContent = pickLabels.more; pickResults.appendChild(more); }
                            renderPicks();
                        }).fail(function(xhr, status) { if (sequence === pickSequence && status !== 'abort') pickResults.textContent = errText; });
                }, 250);
            }
            document.getElementById('epg-pick-clear').addEventListener('click', function() { pickedEntries = []; activatePicks(); });
            pickSearch.addEventListener('input', searchPicks); pickSource.addEventListener('change', searchPicks);
            renderPicks(); searchPicks(); updateManualEpgState();
        }

        // ---- EPG tab: source → channel → language cascade ----
        var rEPG = <?= json_encode($rEPGJS); ?>;
        if (document.getElementById('epg_id')) {
            $('#epg_id, #channel_id, #epg_lang').select2({
                width: '100%',
                dropdownParent: $('#epg-xmltv')
            });

            function selectEPGSource() {
                var epgId = $('#epg_id').val(),
                    ch = $('#channel_id').empty();
                $('#epg_lang').empty();
                if (rEPG[epgId]) {
                    $.each(rEPG[epgId], function(key, data) {
                        ch.append(new Option(data.display_name, key, false, false));
                    });
                }
                ch.trigger('change');
            }

            function selectEPGID() {
                var epgId = $('#epg_id').val(),
                    chId = $('#channel_id').val(),
                    lang = $('#epg_lang').empty();
                if (rEPG[epgId] && rEPG[epgId][chId]) {
                    $.each(rEPG[epgId][chId].langs, function(i, data) {
                        lang.append(new Option(data, data, false, false));
                    });
                }
                lang.trigger('change');
            }
            $('#epg_id').on('change', selectEPGSource);
            $('#channel_id').on('change', selectEPGID);


        }

        // ---- EPG picon prompt: offer to use the EPG channel icon as the stream logo ----
        window.offerEpgPicon = function(url) {
            var iconField = document.getElementById('stream_icon'),
                modalEl = document.getElementById('epgPicon');
            if (!iconField || !modalEl || !url || !window.bootstrap) {
                return;
            }
            var img = document.getElementById('epg-picon');
            if (img) {
                img.src = url;
            }
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        };
        var epgPiconSave = document.getElementById('epg_picon_save');
        if (epgPiconSave) {
            epgPiconSave.addEventListener('click', function() {
                var img = document.getElementById('epg-picon'),
                    iconField = document.getElementById('stream_icon');
                if (img && iconField) {
                    iconField.value = img.getAttribute('src') || '';
                }
                var m = bootstrap.Modal.getInstance(document.getElementById('epgPicon'));
                if (m) {
                    m.hide();
                }
            });
        }

        // ---- Capture tab ----
        $('#capture_server_id').select2({
            width: '100%',
            dropdownParent: $('#tab-capture')
        });

        // ---- RTMP push tab: add/remove target rows, collected into #external_push on submit ----
        if (document.getElementById('datatable-rtmp')) {
            var rServerOptions = <?= json_encode(array_map(static fn(array $rSrv): array => ['id' => (int) $rSrv['id'], 'name' => (string) $rSrv['server_name']], $rServers)); ?>;
            var rtmpBody = document.querySelector('#datatable-rtmp tbody');

            function rtmpServerSelectHtml() {
                var h = '<select class="form-select rtmp-server-select">';
                rServerOptions.forEach(function(s) {
                    h += '<option value="' + s.id + '">' + esc(s.name) + '</option>';
                });
                return h + '</select>';
            }
            $('#datatable-rtmp .rtmp-server-select').select2({
                width: '100%',
                dropdownParent: $('#tab-rtmp')
            });
            var addRtmpBtn = document.getElementById('add-rtmp');
            if (addRtmpBtn) {
                addRtmpBtn.addEventListener('click', function() {
                    var tr = document.createElement('tr');
                    tr.className = 'rtmp-row';
                    tr.innerHTML = '<td class="rtmp-server">' + rtmpServerSelectHtml() + '</td>' +
                        '<td><input type="text" class="form-control rtmp-url-input" value=""></td>' +
                        '<td class="text-center"><button type="button" class="btn btn-label-danger btn-rtmp-remove"><i class="icon-base ti tabler-x"></i></button></td>';
                    rtmpBody.appendChild(tr);
                    $(tr).find('.rtmp-server-select').select2({
                        width: '100%',
                        dropdownParent: $('#tab-rtmp')
                    });
                });
            }
            if (rtmpBody) {
                rtmpBody.addEventListener('click', function(e) {
                    var btn = e.target.closest('.btn-rtmp-remove');
                    if (!btn) {
                        return;
                    }
                    var row = btn.closest('.rtmp-row');
                    if (rtmpBody.querySelectorAll('.rtmp-row').length > 1) {
                        row.remove();
                    } else {
                        $(row).find('.rtmp-server-select').val(rServerOptions.length ? rServerOptions[0].id : '').trigger('change');
                        row.querySelector('.rtmp-url-input').value = '';
                    }
                });
            }
        }

        if (window.flatpickr) {
            flatpickr('#time_to_restart', {
                enableTime: true,
                noCalendar: true,
                dateFormat: 'H:i',
                time_24hr: true
            });
        }

        // ---- logo preview ----
        var ip = document.getElementById('icon-preview');
        if (ip) {
            ip.addEventListener('click', function() {
                var v = document.getElementById('stream_icon').value.trim(),
                    img = document.getElementById('icon-img');
                if (!v) {
                    img.hidden = true;
                    return;
                }
                img.src = 'resize?maxw=512&maxh=512&url=' + encodeURIComponent(v);
                img.hidden = false;
            });
        }

        // ---- sources list ----
        var list = document.getElementById('sources-list');
        if (list) {
            list.addEventListener('click', function(e) {
                var btn = e.target.closest('button');
                if (!btn) {
                    return;
                }
                var row = btn.closest('.source-row');
                if (btn.classList.contains('btn-src-up') && row.previousElementSibling) {
                    row.parentNode.insertBefore(row, row.previousElementSibling);
                } else if (btn.classList.contains('btn-src-down') && row.nextElementSibling) {
                    row.parentNode.insertBefore(row.nextElementSibling, row);
                } else if (btn.classList.contains('btn-src-check')) {
                    checkSource(row, false);
                } else if (btn.classList.contains('js-src-force')) {
                    checkSource(row, true);
                } else if (btn.classList.contains('btn-src-remove')) {
                    if (list.querySelectorAll('.source-row').length > 1) {
                        row.remove();
                    } else {
                        row.querySelector('.src-input').value = '';
                        row.querySelector('.src-info').innerHTML = '';
                    }
                }
            });
        }
        // ---- the source each server is using (On air / Starting / Last used) ----
        // streams_servers.current_source is the source entry as written in the
        // list, so a row matches by its text; golive://… also matches the http://
        // form, in case the scheme was changed since the start. Polled every 15 s
        // while the page is open and visible, so a failover moves the mark.
        <?php if ($rIsEdit && !$rIsImport): ?>
        (function() {
            var streamID = <?= (int) $rStream['id']; ?>;
            var labels = {
                on_air: ['success', <?= json_encode((string) ($language::get('source_on_air') ?: 'On air'), JSON_HEX_TAG | JSON_HEX_AMP); ?>],
                starting: ['warning', <?= json_encode((string) ($language::get('source_starting') ?: 'Starting'), JSON_HEX_TAG | JSON_HEX_AMP); ?>],
                last_used: ['secondary', <?= json_encode((string) ($language::get('source_last_used') ?: 'Last used'), JSON_HEX_TAG | JSON_HEX_AMP); ?>]
            };
            var rank = {on_air: 3, starting: 2, last_used: 1};
            function norm(u) {
                u = String(u || '').trim().replace(/^golives:\/\//i, 'https://').replace(/^golive:\/\//i, 'http://');
                var m = /^([a-z][a-z0-9+.-]*:\/\/)([^\/?#]*)(.*)$/i.exec(u);
                if (m) {
                    var scheme = m[1].toLowerCase(), host = m[2].toLowerCase();
                    host = host.replace(scheme === 'http://' ? /:80$/ : (scheme === 'https://' ? /:443$/ : /$^/), '');
                    u = scheme + host + m[3];
                }
                return u.replace(/\/+$/, '');
            }
            function rowFor(src) {
                var rows = Array.prototype.slice.call(list.querySelectorAll('.source-row'));
                var exact = rows.filter(function(r) { return r.querySelector('.src-input').value.trim() === src.trim(); })[0];
                if (exact) {
                    return exact;
                }
                var n = norm(src);
                return rows.filter(function(r) { return n !== '' && norm(r.querySelector('.src-input').value) === n; })[0] || null;
            }
            function paint(servers) {
                list.querySelectorAll('.source-row').forEach(function(r) {
                    r.classList.remove('src-live', 'src-starting', 'src-last');
                    r.querySelector('.src-onair').innerHTML = '';
                    delete r.dataset.onair;
                });
                var named = servers.length > 1;
                servers.forEach(function(s) {
                    var row = rowFor(s.source), l = labels[s.state];
                    if (!row || !l) {
                        return;
                    }
                    var badge = document.createElement('span');
                    badge.className = 'badge rounded-pill bg-label-' + l[0];
                    var dot = document.createElement('span');
                    dot.className = 'dot';
                    badge.appendChild(dot);
                    badge.appendChild(document.createTextNode(named ? l[1] + ': ' + s.server : l[1]));
                    row.querySelector('.src-onair').appendChild(badge);
                    if ((rank[s.state] || 0) > (rank[row.dataset.onair] || 0)) {
                        row.dataset.onair = s.state;
                    }
                });
                list.querySelectorAll('.source-row').forEach(function(r) {
                    var st = r.dataset.onair;
                    if (st) {
                        r.classList.add(st === 'on_air' ? 'src-live' : (st === 'starting' ? 'src-starting' : 'src-last'));
                    }
                });
            }
            var last = [];
            function poll() {
                if (document.hidden) {
                    return;
                }
                $.ajax({url: './api?action=source_onair&id=' + streamID, dataType: 'json', timeout: 10000}).done(function(r) {
                    if (r && r.ok) {
                        last = r.servers || [];
                        paint(last);
                    }
                });
            }
            // A row moved, added or edited keeps its mark: repaint from the last answer.
            list.addEventListener('click', function() { setTimeout(function() { paint(last); }, 0); });
            list.addEventListener('input', function() { paint(last); });
            poll();
            setInterval(poll, 15000);
            document.addEventListener('visibilitychange', poll);
        })();
        <?php endif; ?>
        window.addStream = function(url, keepOpen) {
            var rows = list.querySelectorAll('.source-row'),
                last = rows[rows.length - 1];
            if (last.querySelector('.src-input').value.length > 0) {
                var clone = rows[0].cloneNode(true);
                clone.querySelector('.src-input').value = '';
                clone.querySelector('.src-info').innerHTML = '';
                clone.querySelector('.src-onair').innerHTML = '';
                clone.querySelector('.src-problem').textContent = '';
                clone.querySelector('.src-input').classList.remove('is-invalid');
                clone.classList.remove('src-live', 'src-starting', 'src-last');
                list.appendChild(clone);
                last = clone;
            }
            if (url) {
                last.querySelector('.src-input').value = url;
                var m = keepOpen ? null : bootstrap.Modal.getInstance(document.getElementById('providerModal'));
                if (m) {
                    m.hide();
                }
            }
        };
        var addBtn = document.getElementById('add-source');
        if (addBtn) {
            addBtn.addEventListener('click', function() {
                window.addStream();
            });
        }
        var probingBadge = '<span class="badge bg-label-secondary"><span class="spinner-border spinner-border-sm me-1" style="width:.7rem;height:.7rem;vertical-align:-1px"></span>Probing…</span>';

        // Probe through the first selected server, with the stream's own user agent,
        // proxy, cookies and headers, as the real stream fetches the source.
        function probeURL(url) {
            var onlineSrv = $('#server_tree').jstree(true).get_json('source', {
                flat: true
            });
            var server = (onlineSrv[1] !== undefined) ? onlineSrv[1].id : '';
            return './api?action=probe_stream&url=' + encodeURIComponent(url) + '&user_agent=' + encodeURIComponent($('#user_agent').val()) + '&proxy=' + encodeURIComponent($('#http_proxy').val()) + '&cookies=' + encodeURIComponent($('#cookie').val()) + '&headers=' + encodeURIComponent($('#headers').val()) + '&server=' + server;
        }

        // A picture of what a source shows now, taken on MAIN with the stream's
        // fetch options (action=source_preview). One source at a time: each check
        // is a connection to the provider.
        function previewURL(url, force) {
            return './api?action=source_preview&url=' + encodeURIComponent(url) + '&user_agent=' + encodeURIComponent($('#user_agent').val() || '') + '&proxy=' + encodeURIComponent($('#http_proxy').val() || '') + '&cookies=' + encodeURIComponent($('#cookie').val() || '') + '&headers=' + encodeURIComponent($('#headers').val() || '') + (force ? '&force=1' : '');
        }
        function previewHtml(r, small) {
            if (r && r.ok) {
                var t = new Date((r.taken || 0) * 1000).toLocaleTimeString([], {hour: '2-digit', minute: '2-digit', second: '2-digit'});
                return '<figure class="m-0 mt-2"><img src="' + r.image + '" alt="" class="rounded border js-shot" title="' + esc(<?= json_encode($language::get('click_to_enlarge') ?: 'Click to enlarge'); ?>).replace(/"/g, '&quot;') + '" style="width:' + (small ? '120px' : '240px') + ';max-width:100%;display:block;cursor:zoom-in">' +
                    (small ? '' : '<figcaption class="small text-body-secondary mt-1">' + esc(t) + '</figcaption>') + '</figure>';
            }
            return '<span class="badge bg-label-danger text-wrap text-start mt-1"><i class="icon-base ti tabler-photo-off me-1"></i>' + esc((r && r.error) || errText) + '</span>';
        }
        // A picture opens large on top of everything (the Providers list too):
        // a click or Esc closes it.
        var shotZoom = null;
        function closeShot() {
            if (shotZoom) {
                shotZoom.remove();
                shotZoom = null;
            }
        }
        document.addEventListener('click', function(e) {
            var img = e.target.closest ? e.target.closest('.js-shot') : null;
            if (!img) {
                return;
            }
            e.preventDefault();
            e.stopPropagation();
            closeShot();
            shotZoom = document.createElement('div');
            shotZoom.setAttribute('role', 'dialog');
            shotZoom.setAttribute('aria-modal', 'true');
            shotZoom.style.cssText = 'position:fixed;inset:0;z-index:2100;background:rgba(10,14,25,.85);display:flex;align-items:center;justify-content:center;cursor:zoom-out;padding:2vh 2vw';
            var big = document.createElement('img');
            big.src = img.src;
            big.alt = '';
            big.style.cssText = 'max-width:96vw;max-height:94vh;border-radius:8px;box-shadow:0 8px 40px rgba(0,0,0,.5);image-rendering:auto';
            shotZoom.appendChild(big);
            shotZoom.addEventListener('click', closeShot);
            document.body.appendChild(shotZoom);
        }, true);
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape' && shotZoom) {
                e.stopPropagation();
                closeShot();
            }
        }, true);

        var checking = false;
        function checkSource(row, force) {
            var url = row.querySelector('.src-input').value.trim();
            var info = row.querySelector('.src-info');
            if (!url || checking) {
                return;
            }
            checking = true;
            info.innerHTML = probingBadge;
            // The picture first: it is refused before any connection when the
            // account feeds a running stream; then the codecs, one connection after
            // the other.
            $.ajax({url: previewURL(url, force), dataType: 'json', timeout: 45000}).done(function(r) {
                if (r && r.conflict) {
                    info.innerHTML = '<div class="alert alert-warning py-2 px-3 mt-1 mb-0 small">' + esc(r.error) +
                        ' <button type="button" class="btn btn-sm btn-warning ms-1 js-src-force">' + esc(<?= json_encode($language::get('check_anyway') ?: 'Check anyway'); ?>) + '</button></div>';
                    checking = false;
                    return;
                }
                var shot = previewHtml(r, false);
                if (!r || !r.ok) {
                    info.innerHTML = shot; // no picture: the codecs would fail the same way
                    checking = false;
                    return;
                }
                info.innerHTML = probingBadge + shot;
                $.get(probeURL(url)).always(function(data) {
                    info.innerHTML = renderProbe(typeof data === 'string' ? data : '') + shot;
                    checking = false;
                });
            }).fail(function() {
                info.innerHTML = previewHtml(null, false);
                checking = false;
            });
        }

        var scanBtn = document.getElementById('scan-sources');
        if (scanBtn) {
            scanBtn.addEventListener('click', function() {
                list.querySelectorAll('.source-row').forEach(function(row) {
                    var url = row.querySelector('.src-input').value;
                    if (!url) {
                        return;
                    }
                    var info = row.querySelector('.src-info');
                    info.innerHTML = probingBadge;
                    $.get(probeURL(url), function(data) {
                        info.innerHTML = renderProbe(data);
                    });
                });
            });
        }

        // ---- custom map: scan the source, click a row to toggle its -map ----
        var mapField = $('#custom_map');
        var mapResult = $('#map-result');

        function mapPattern(spec) {
            return new RegExp('(^|\\s)-map\\s+' + spec + '(?=\\s|$)');
        }

        function markMapRows() {
            mapResult.find('tr[data-map]').each(function() {
                $(this).toggleClass('table-primary', mapPattern($(this).attr('data-map')).test(mapField.val()));
            });
        }

        function streamDetails(s) {
            if (s.codec_type === 'video') {
                var fps = String(s.avg_frame_rate || s.r_frame_rate || '').split('/');
                var rate = (fps.length === 2 && +fps[1]) ? Math.round(fps[0] / fps[1] * 100) / 100 : 0;
                return (s.width ? s.width + 'x' + s.height : '') + (rate ? ' @ ' + rate + ' fps' : '');
            }
            if (s.codec_type === 'audio') {
                return (s.sample_rate ? s.sample_rate + ' Hz' : '') + (s.channels ? ', ' + s.channels + ' ch' : '') + (s.channel_layout ? ' (' + s.channel_layout + ')' : '');
            }
            return '';
        }

        $('#scan-map').on('click', function() {
            var url = $('#sources-list .src-input').filter(function() {
                return this.value;
            }).first().val();
            if (!url) {
                mapResult.html('<span class="badge bg-label-warning">' + esc(<?= json_encode($language::get('custom_map_no_source')); ?>) + '</span>');
                return;
            }
            mapResult.html(probingBadge);
            $.getJSON(probeURL(url) + '&map=1').done(function(info) {
                var streams = (info && Array.isArray(info.streams)) ? info.streams : [];
                if (!streams.length) {
                    mapResult.html('<span class="badge bg-label-danger"><i class="icon-base ti tabler-alert-triangle me-1"></i>' + esc(<?= json_encode($language::get('probe_failed')); ?>) + '</span>');
                    return;
                }
                var html = '<div class="table-responsive"><table class="table table-sm table-hover mb-0"><thead><tr>' +
                    <?= json_encode(array_map(fn($rKey) => $language::get($rKey), ['map', 'type', 'codec', 'details', 'language'])); ?>.map(function(t) {
                        return '<th>' + esc(t) + '</th>';
                    }).join('') +
                    '</tr></thead><tbody>';
                streams.forEach(function(s, i) {
                    var spec = '0:' + (parseInt(s.index, 10) >= 0 ? parseInt(s.index, 10) : i);
                    html += '<tr data-map="' + spec + '" style="cursor:pointer"><td><code>' + spec + '</code></td><td>' + esc(s.codec_type) + '</td><td>' + esc(s.codec_name) +
                        '</td><td>' + esc(streamDetails(s)) + '</td><td>' + esc((s.tags && s.tags.language) || '') + '</td></tr>';
                });
                mapResult.html(html + '</tbody></table></div>');
                markMapRows();
            }).fail(function() {
                mapResult.html('<span class="badge bg-label-danger">' + esc(errText) + '</span>');
            });
        });

        mapResult.on('click', 'tr[data-map]', function() {
            var spec = $(this).attr('data-map');
            var value = mapField.val();
            value = mapPattern(spec).test(value) ? value.replace(mapPattern(spec), ' ') : value + ' -map ' + spec;
            mapField.val(value.replace(/\s+/g, ' ').trim());
            markMapRows();
        });

        $('#clear-map').on('click', function() {
            mapField.val('');
            markMapRows();
        });
        mapField.on('input', markMapRows);

        // ---- provider search ----
        var provBtn = document.getElementById('provider-streams');
        if (provBtn) {
            function escAttr(s) {
                return esc(s).replace(/"/g, '&quot;');
            }
            function providerIcon(url) {
                return url ? '<img loading="lazy" src="' + escAttr(url) + '" alt="" style="max-height:36px;max-width:64px;object-fit:contain" onerror="this.remove()">' : '<i class="icon-base ti tabler-photo-off text-muted"></i>';
            }
            // The provider, its connections in use / allowed and its expiry, shown (not in a tooltip).
            function providerCell(row) {
                var active = parseInt(row.provider_active, 10), max = parseInt(row.provider_max, 10);
                var full = !isNaN(active) && !isNaN(max) && max > 0 && active >= max;
                return '<div class="fw-medium text-body">' + esc(row.provider_name) + '</div>' +
                    '<div class="d-flex flex-wrap gap-1 mt-1">' +
                    '<span class="badge ' + (full ? 'bg-label-danger' : 'bg-label-secondary') + '" title="' + escAttr(<?= json_encode($language::get('connections')); ?>) + '"><i class="icon-base ti tabler-plug-connected icon-14px me-1"></i>' + esc(row.provider_active || '0') + ' / ' + esc(row.provider_max) + '</span>' +
                    (row.provider_expires_date ? '<span class="badge bg-label-secondary" title="' + escAttr(<?= json_encode($language::get('expires')); ?>) + '"><i class="icon-base ti tabler-calendar icon-14px me-1"></i>' + esc(row.provider_expires_date) + '</span>' : '') +
                    '</div>';
            }
            function providerNameCell(row) {
                return '<div class="fw-medium text-body">' + esc(row.name) + '</div>' +
                    '<small class="text-muted">' + (row.category ? esc(row.category) + ' · ' : '') + 'ID ' + esc(String(row.provider_stream_id || '')) + '</small>';
            }
            function providerAddButton(row) {
                var added = sourceListed(row.stream_url);
                return '<div class="d-flex flex-wrap justify-content-center gap-1">' +
                    '<button type="button" class="btn btn-sm ' + (added ? 'btn-label-success' : 'btn-primary') + ' prov-add" data-name="' + escAttr(row.name) + '" data-url="' + escAttr(row.stream_url) + '"' + (added ? ' disabled' : '') + '>' +
                    '<i class="icon-base ti ' + (added ? 'tabler-check' : 'tabler-plus') + ' icon-14px me-1"></i>' + esc(added ? <?= json_encode($language::get('added') ?: 'Added'); ?> : <?= json_encode($language::get('add') ?: 'Add'); ?>) + '</button>' +
                    '<button type="button" class="btn btn-sm btn-label-secondary text-wrap prov-check" data-url="' + escAttr(row.stream_url) + '">' + esc(<?= json_encode($language::get('scan_source')); ?>) + '</button>' +
                    '</div>';
            }
            // Is this URL among the stream's sources already?
            function sourceListed(url) {
                return Array.prototype.some.call(document.querySelectorAll('.src-input'), function(i) { return i.value.trim() === url; });
            }
            var provTable = $('#datatable-provider-streams').DataTable({
                serverSide: true,
                searchDelay: 250,
                responsive: false,
                // No column order by default: the server puts the closest names first.
                order: [],
                pageLength: <?= (int) ($rSettings['default_entries'] ?? 10) ?: 10; ?>,
                ajax: {
                    url: './table',
                    data: function(d) {
                        d.id = 'provider_streams';
                        d.type = 'live';
                    }
                },
                columns: [{
                    data: 'stream_icon',
                    className: 'dt-center align-middle',
                    orderable: false,
                    render: function(d) {
                        return providerIcon(d);
                    }
                }, {
                    data: 'name',
                    className: 'align-middle',
                    render: function(d, t, row) {
                        return providerNameCell(row);
                    }
                }, {
                    data: 'provider_name',
                    className: 'align-middle',
                    render: function(d, t, row) {
                        return providerCell(row);
                    }
                }, {
                    data: null,
                    className: 'dt-center',
                    orderable: false,
                    render: function(d, t, row) {
                        return providerAddButton(row);
                    }
                }]
            });
            var providerProbeRequest = null;
            var providerProbeSequence = 0;
            $('#datatable-provider-streams tbody').on('click', '.prov-check', function() {
                if (providerProbeRequest) { return; }
                var button = this;
                var sequence = ++providerProbeSequence;
                button.textContent = <?= json_encode($language::get('loading')); ?> + '…';
                button.classList.remove('btn-label-success', 'btn-label-danger');
                button.classList.add('btn-label-info');
                button.setAttribute('aria-live', 'polite');
                button.disabled = true;
                // The picture first, in place of the logo: refused before any
                // connection when the account feeds a running stream. Then the codecs.
                var row = button.closest ? button.closest('tr') : null;
                var cell = row ? row.querySelector('td') : null;
                var probing = false;
                var finish = function() {
                    button.disabled = false;
                    if (sequence === providerProbeSequence) { providerProbeRequest = null; }
                };
                var mark = function(text, tone) {
                    if (sequence !== providerProbeSequence) { return; }
                    button.textContent = text;
                    button.classList.remove('btn-label-info');
                    button.classList.add(tone);
                };
                var probe = function() {
                    probing = true;
                    providerProbeRequest = $.ajax({ url: probeURL(button.dataset.url), dataType: 'html', timeout: 45000 })
                        .done(function(data) {
                            if (sequence !== providerProbeSequence) { return; }
                            var rows = $('<div>').html(data).find('tr');
                            var online = rows.length > 1;
                            var details = online ? rows.eq(1).find('td').map(function() { return $(this).text().replace(/\s+/g, ' ').trim(); }).get().slice(0, 4).filter(Boolean).join(' · ') : '';
                            mark(online ? <?= json_encode($language::get('online')); ?> + (details ? ' · ' + details : '') : <?= json_encode($language::get('probe_failed')); ?>, online ? 'btn-label-success' : 'btn-label-danger');
                        })
                        .fail(function() { mark(<?= json_encode($language::get('probe_failed')); ?>, 'btn-label-danger'); })
                        .always(finish);
                };
                providerProbeRequest = $.ajax({ url: previewURL(button.dataset.url, false), dataType: 'json', timeout: 45000 })
                    .done(function(r) {
                        if (sequence !== providerProbeSequence) { return; }
                        if (r && r.conflict) {
                            if (cell) { cell.innerHTML = '<span class="badge bg-label-warning text-wrap" title="' + escAttr(r.error) + '">' + esc(<?= json_encode($language::get('account_busy') ?: 'Account in use'); ?>) + '</span>'; }
                            mark(<?= json_encode($language::get('account_busy') ?: 'Account in use'); ?>, 'btn-label-warning');
                            return;
                        }
                        if (cell) { cell.innerHTML = previewHtml(r, true); }
                        probe();
                    })
                    .fail(function() {
                        // no picture (or closed): the codecs still tell whether it plays
                        if (sequence === providerProbeSequence) { probe(); }
                    })
                    .always(function() {
                        if (!probing) { finish(); }
                    });
            });
            document.getElementById('providerModal').addEventListener('hidden.bs.modal', function() {
                providerProbeSequence++;
                if (providerProbeRequest) { providerProbeRequest.abort(); providerProbeRequest = null; }
            });
            // Add as one more source and stay in the list, so several can be added.
            $('#datatable-provider-streams tbody').on('click', '.prov-add', function() {
                addStream(this.dataset.url, true);
                this.disabled = true;
                this.classList.remove('btn-primary');
                this.classList.add('btn-label-success');
                this.innerHTML = '<i class="icon-base ti tabler-check icon-14px me-1"></i>' + esc(<?= json_encode($language::get('added') ?: 'Added'); ?>);
            });
            provBtn.addEventListener('click', function() {
                provTable.order([]).search(document.getElementById('stream_display_name') ? document.getElementById('stream_display_name').value : '').draw();
                bootstrap.Modal.getOrCreateInstance(document.getElementById('providerModal')).show();
            });
        }

        // ---- jstree server tree + evaluateServers ----
        function evaluateServers() {
            var v = $('#vframes_server_id').val(),
                t = $('#tv_archive_server_id').val(),
                o = $('#on_demand').val();
            $('#on_demand').empty();
            $('#vframes_server_id').empty().append(new Option('Disabled', 0));
            $('#tv_archive_server_id').empty().append(new Option('Disabled', 0));
            $($('#server_tree').jstree(true).get_json('source', {
                flat: true
            })).each(function(i, val) {
                if (val.parent !== '#') {
                    $('#vframes_server_id').append(new Option(val.text, val.id));
                    $('#tv_archive_server_id').append(new Option(val.text, val.id));
                    $('#on_demand').append(new Option(val.text, val.id));
                }
            });
            $('#vframes_server_id').val(v || 0).trigger('change');
            $('#tv_archive_server_id').val(t || 0).trigger('change');
            $('#on_demand').val(o).trigger('change');
        }
        $('#server_tree')
            .on('redraw.jstree', function() {
                evaluateServers();
            })
            .on('select_node.jstree', function(e, data) {
                if (data.node.id === 'source' || data.node.id === 'offline') {
                    return;
                }
                var to = (data.node.parent === 'offline') ? 'source' : 'offline';
                $('#server_tree').jstree('move_node', data.node.id, to, to === 'source' ? 'last' : 'first');
            })
            .jstree({
                core: {
                    check_callback: function(op, node, parent) {
                        if (op === 'move_node') {
                            if (node.id === 'offline' || node.id === 'source') {
                                return false;
                            }
                            if (parent.id === '#') {
                                return false;
                            }
                            if (parent.id > 0 && $('#direct_proxy').is(':checked')) {
                                return false;
                            }
                            return true;
                        }
                        return true;
                    },
                    data: <?= json_encode($rServerTree); ?>
                },
                plugins: ['dnd']
            });

        // ---- direct source / proxy enable-disable ----
        var dsFields = ['llod', 'fps_restart', 'fps_threshold', 'adaptive_link', 'custom_sid', 'custom_ffmpeg', 'force_ffmpeg', 'read_native', 'gen_timestamps', 'stream_all', 'allow_record', 'rtmp_output', 'delay_minutes', 'custom_map', 'probesize_ondemand', 'transcode_profile_id', 'days_to_restart', 'time_to_restart', 'on_demand', 'tv_archive_duration', 'tv_archive_server_id', 'vframes_server_id', 'restart_on_edit'];

        function setDis(id, off) {
            var el = document.getElementById(id);
            if (el) {
                el.disabled = off;
                if ($(el).hasClass('select2-hidden-accessible')) {
                    $(el).prop('disabled', off).trigger('change.select2');
                }
            }
        }

        function evaluateDirectSource() {
            var ds = document.getElementById('direct_source').checked,
                dp = document.getElementById('direct_proxy').checked;
            dsFields.forEach(function(id) {
                setDis(id, ds);
            });
            setDis('direct_proxy', !ds);
            ['user_agent', 'http_proxy', 'cookie', 'headers'].forEach(function(id) {
                setDis(id, !(dp || !ds));
            });
        }
        document.getElementById('direct_source').addEventListener('change', evaluateDirectSource);
        document.getElementById('direct_proxy').addEventListener('change', evaluateDirectSource);
        evaluateDirectSource();

        // ---- a source that cannot be right: marked as it is typed, asked about on Save ----
        // A scheme this node reads (core's or a module driver's) then ://; for the
        // web schemes no space and no backslash. rtmp:// may carry options after a space.
        var srcText = {
            mixed: <?= json_encode((string) ($language::get('source_mixed') ?: 'This channel mixes golive:// and http(s):// sources (http: source {sources}). golive only switches between golive:// sources; on the others the panel restarts the channel with ffmpeg.'), JSON_HEX_TAG | JSON_HEX_AMP); ?>,
            askMixed: <?= json_encode((string) ($language::get('source_mixed_ask') ?: 'Save anyway?'), JSON_HEX_TAG | JSON_HEX_AMP); ?>,
            colon: <?= json_encode((string) ($language::get('source_missing_colon') ?: 'The colon after the scheme is missing (http://, golive://).'), JSON_HEX_TAG | JSON_HEX_AMP); ?>,
            scheme: <?= json_encode((string) ($language::get('source_no_scheme') ?: 'It does not start with a scheme such as http://, https:// or golive://.'), JSON_HEX_TAG | JSON_HEX_AMP); ?>,
            space: <?= json_encode((string) ($language::get('source_has_space') ?: 'It has a space: an address cannot.'), JSON_HEX_TAG | JSON_HEX_AMP); ?>,
            slash: <?= json_encode((string) ($language::get('source_has_backslash') ?: 'It has a backslash: an address uses forward slashes (/).'), JSON_HEX_TAG | JSON_HEX_AMP); ?>,
            unknown: <?= json_encode((string) ($language::get('source_unknown_scheme') ?: 'Nothing on this panel reads {scheme}://.'), JSON_HEX_TAG | JSON_HEX_AMP); ?>,
            meant: <?= json_encode((string) ($language::get('source_did_you_mean') ?: 'Did you mean {scheme}://?'), JSON_HEX_TAG | JSON_HEX_AMP); ?>,
            ask: <?= json_encode((string) ($language::get('sources_look_wrong') ?: 'Some sources look wrong (marked in red). Save anyway?'), JSON_HEX_TAG | JSON_HEX_AMP); ?>
        };
        var srcSchemes = <?= json_encode(array_values(SourceDriverRegistry::schemes())); ?>;
        function schemeDistance(a, b) {
            var row = [], i, j, prev, tmp;
            for (j = 0; j <= b.length; j++) row[j] = j;
            for (i = 1; i <= a.length; i++) {
                prev = row[0];
                row[0] = i;
                for (j = 1; j <= b.length; j++) {
                    tmp = row[j];
                    row[j] = Math.min(row[j] + 1, row[j - 1] + 1, prev + (a[i - 1] === b[j - 1] ? 0 : 1));
                    prev = tmp;
                }
            }
            return row[b.length];
        }
        function sourceProblem(v) {
            v = String(v || '').trim();
            if (v === '') {
                return '';
            }
            var m = /^([a-z][a-z0-9+.-]*):\/\//i.exec(v);
            if (!m) {
                return /^[a-z][a-z0-9+.-]*\/\//i.test(v) ? srcText.colon : srcText.scheme;
            }
            var scheme = m[1].toLowerCase();
            if (srcSchemes.indexOf(scheme) === -1) {
                var near = srcSchemes.filter(function(k) { return schemeDistance(scheme, k) === 1; });
                return srcText.unknown.replace('{scheme}', scheme) + (near.length ? ' ' + srcText.meant.replace('{scheme}', near.join(':// / ')) : '');
            }
            if (/^(https?|golives?)$/i.test(m[1])) {
                if (/\s/.test(v)) {
                    return srcText.space;
                }
                if (v.indexOf('\\') !== -1) {
                    return srcText.slash;
                }
            }
            return '';
        }
        // golive:// beside http(s)://: golive moves only between golive:// sources, so on
        // the others the panel restarts the channel with ffmpeg. Returns the numbers of
        // the http(s) ones, or none when the list is all of one kind. An HLS address
        // (.m3u8) is left out and never rewritten: golive reads MPEG-TS only, so
        // http(s):// is the right way to list it.
        function isHls(v) {
            return /\.m3u8([?#]|$)/i.test(String(v).trim());
        }
        function mixedSources(values) {
            var golive = false, http = [];
            values.forEach(function(v, i) {
                v = String(v || '').trim();
                if (/^golives?:\/\//i.test(v)) {
                    golive = true;
                } else if (/^https?:\/\//i.test(v) && !isHls(v)) {
                    http.push(i + 1);
                }
            });
            return golive ? http : [];
        }
        function asGolive(v) {
            return isHls(v) ? v : String(v).trim().replace(/^http(s?):\/\//i, function(m, s) { return 'golive' + s.toLowerCase() + '://'; });
        }
        function markSource(row) {
            var input = row.querySelector('.src-input'), note = row.querySelector('.src-problem');
            var p = sourceProblem(input.value);
            input.classList.toggle('is-invalid', p !== '');
            note.textContent = p;
            return p;
        }
        function badSources() {
            return Array.prototype.slice.call(list.querySelectorAll('.source-row')).filter(function(r) { return markSource(r) !== ''; });
        }
        list.addEventListener('input', function(e) {
            var row = e.target.closest ? e.target.closest('.source-row') : null;
            if (row && e.target.classList.contains('src-input')) {
                markSource(row);
            }
        });
        badSources();
        var mixedBox = document.getElementById('sources-mixed');
        function sourceInputs() {
            return Array.prototype.slice.call(list.querySelectorAll('.src-input'));
        }
        function markMixed() {
            var n = mixedSources(sourceInputs().map(function(i) { return i.value; }));
            var text = n.length ? srcText.mixed.replace('{sources}', n.join(', ')) : '';
            mixedBox.hidden = !n.length;
            mixedBox.classList.toggle('d-flex', n.length > 0);
            mixedBox.firstElementChild.textContent = text;
            var tab = document.querySelector('[data-bs-target="#tab-sources"]'), dot = tab && tab.querySelector('.src-mixed-dot');
            if (tab && n.length && !dot) {
                tab.insertAdjacentHTML('beforeend', '<i class="src-mixed-dot icon-base ti tabler-alert-triangle text-warning ms-1"></i>');
            } else if (dot && !n.length) {
                dot.remove();
            }
            return text;
        }
        mixedBox.querySelector('button').addEventListener('click', function() {
            sourceInputs().forEach(function(i) {
                i.value = asGolive(i.value);
                i.dispatchEvent(new Event('input', {bubbles: true}));
            });
        });
        list.addEventListener('input', markMixed);
        // Rows added, removed or moved (Add, Providers, the arrows): the value is set after the row is in.
        new MutationObserver(function() { setTimeout(markMixed, 0); }).observe(list, {childList: true});
        document.addEventListener('hidden.bs.modal', markMixed); // Providers can also fill the empty first row
        markMixed();
        var sourcesConfirmed = false;

        // ---- submit ----
        document.getElementById('stream-form').addEventListener('submit', function(e) {
            e.preventDefault();
            if (!isImport && !document.getElementById('stream_display_name').value.trim()) {
                xcToast(errText, 'error');
                return;
            }
            if (isImport && !document.getElementById('m3u_file').value) {
                xcToast(errText, 'error');
                return;
            }
            if (!isImport && !sourcesConfirmed && badSources().length) {
                var form = e.target;
                xcConfirm(srcText.ask).then(function(ok) {
                    if (ok) {
                        sourcesConfirmed = true;
                        form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit', {cancelable: true}));
                    }
                });
                return;
            }
            var mixed = !isImport && !sourcesConfirmed ? markMixed() : '';
            if (mixed) {
                var mixedForm = e.target;
                xcConfirm(mixed + ' ' + srcText.askMixed).then(function(ok) {
                    if (ok) {
                        sourcesConfirmed = true;
                        mixedForm.requestSubmit ? mixedForm.requestSubmit() : mixedForm.dispatchEvent(new Event('submit', {cancelable: true}));
                    }
                });
                return;
            }
            sourcesConfirmed = false;
            document.getElementById('server_tree_data').value = JSON.stringify($('#server_tree').jstree(true).get_json('source', {
                flat: true
            }));
            document.getElementById('category_create_list').value = collectNew('#category_id');
            document.getElementById('bouquet_create_list').value = collectNew('#bouquets');
            var epExt = document.getElementById('external_push');
            if (epExt && document.getElementById('datatable-rtmp')) {
                var rtmpPush = {};
                document.querySelectorAll('#datatable-rtmp tbody .rtmp-row').forEach(function(row) {
                    var selEl = row.querySelector('.rtmp-server-select');
                    var sid = selEl ? $(selEl).val() : '';
                    var url = row.querySelector('.rtmp-url-input').value;
                    if (sid > 0 && url.length > 0) {
                        if (!rtmpPush[sid]) {
                            rtmpPush[sid] = [];
                        }
                        rtmpPush[sid].push(url);
                    }
                });
                epExt.value = JSON.stringify(rtmpPush);
            }
            document.querySelectorAll('#stream-form :disabled').forEach(function(el) {
                el.disabled = false;
            });
            var btn = document.getElementById('stream-submit');
            btn.disabled = true;
            fetch('post.php?action=stream', {
                    method: 'POST',
                    body: new FormData(e.target),
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                })
                .then(function(r) {
                    return r.text();
                })
                .then(function(txt) {
                    var dt;
                    try {
                        dt = JSON.parse(txt);
                    } catch (err) {
                        dt = {
                            result: false
                        };
                    }
                    if (dt && dt.result !== false) {
                        if (window.parent !== window) {
                            window.parent.postMessage('xcModalSaved', '*');
                        } else {
                            window.location.href = dt.location || 'streams';
                        }
                        return;
                    }
                    btn.disabled = false;
                    evaluateDirectSource();
                    xcToast((dt && dt.message) || errText, 'error');
                })
                .catch(function() {
                    btn.disabled = false;
                    evaluateDirectSource();
                    xcToast(errText, 'error');
                });
        });
    })();
</script>
</body>

</html>