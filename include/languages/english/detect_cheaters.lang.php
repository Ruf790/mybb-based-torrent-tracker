<?php
/**
 * Language file: detect_cheaters (English)
 * Usage: $lang->load('detect_cheaters'); echo $lang->detect_cheaters['key'];
 * Placeholders (%s / %d) are for sprintf().
 */
$language['detect_cheaters'] = array
(
    // ── Page / errors ─────────────────────────────────────────────
    'page_title'          => 'Cheater Detection System',
    'page_title_error'    => 'Cheater Detection System - Error',
    'db_error_title'      => 'Database Error:',
    'db_error_text'       => 'Unable to retrieve cheater data. Please try again later.',

    // ── Header ────────────────────────────────────────────────────
    'heading'             => 'Cheater Detection',
    'subheading'          => 'Snatches with upload but zero download on non-free torrents',
    'rule_uploaded'       => 'Uploaded > %s',
    'rule_downloaded'     => 'Downloaded = 0',
    'rule_leechtime'      => 'Leech time = 0',
    'rule_notfree'        => 'Not free / silver',
    'rule_enabled'        => 'Enabled, not banned',

    // ── Statistics ────────────────────────────────────────────────
    'stat_snatches'       => 'Suspicious snatches',
    'stat_users'          => 'Users involved',
    'stat_uploaded'       => 'Uploaded total',
    'stat_highrisk'       => 'High risk',

    // ── Table ─────────────────────────────────────────────────────
    'table_title'         => 'Suspicious Activity',
    'showing_range'       => '%s–%s of %s',
    'page_of'             => 'page %d/%d',
    'th_user'             => 'User',
    'th_torrent'          => 'Torrent',
    'th_uploaded'         => 'Uploaded',
    'th_client'           => 'Client',
    'th_time'             => 'Time',
    'th_actions'          => 'Actions',

    // ── Row ───────────────────────────────────────────────────────
    'no_group'            => 'No Group',
    'risk_high'           => 'High risk',
    'risk_check'          => 'Check',
    'risk_why_never'      => 'User has never downloaded anything, but uploaded on a non-free torrent',
    'risk_why_fast'       => 'Average upload speed is above %s/s',
    'risk_why_upload'     => 'Upload without any download on this torrent',
    'deleted_torrent'     => 'Deleted torrent #%d',
    'seeders'             => 'Seeders',
    'leechers'            => 'Leechers',
    'avg_speed'           => '%s/s avg',
    'speed_na'            => 'speed n/a',
    'unknown'             => 'Unknown',
    'click_to_copy'       => 'Click to copy',
    'port_click_to_copy'  => 'Port — click to copy',
    'act_profile'         => 'Profile',
    'act_edit_user'       => 'Edit user',
    'act_torrent'         => 'Torrent',

    // ── Torrent flags (tooltips) ──────────────────────────────────
    'flag_anonymous'      => 'Anonymous torrent',
    'flag_deleted'        => 'Torrent deleted',
    'flag_active'         => 'Active torrent',
    'flag_dead'           => 'Dead torrent',

    // ── User popover ──────────────────────────────────────────────
    'pop_joined'          => 'Joined',
    'pop_lastseen'        => 'Last Seen',
    'pop_downloaded'      => 'Downloaded',
    'pop_uploaded'        => 'Uploaded',
    'pop_ratio'           => 'Ratio',

    // ── Empty state ───────────────────────────────────────────────
    'empty_title'         => 'No suspicious activity found',
    'empty_text'          => 'All users appear to be following the rules.',

    // ── Legend ────────────────────────────────────────────────────
    'legend'              => 'Legend',
    'legend_flags'        => 'Torrent flags',
    'legend_free'         => 'Free',
    'legend_silver'       => 'Silver',
    'legend_requested'    => 'Requested',
    'legend_anonymous'    => 'Anonymous',
    'legend_doubleup'     => 'Double upload',
    'legend_sticky'       => 'Sticky',
    'legend_active'       => 'Active',
    'legend_dead_nuked'   => 'Dead / nuked',
    'legend_risk'         => 'Risk level',
    'legend_high_desc'    => 'User never downloaded anything, or average upload > %s/s',
    'legend_check_desc'   => 'Upload without download on this torrent',
    'legend_note'         => 'This is a heuristic, not proof. Check peers and client history before taking action.',
);
