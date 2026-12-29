<?php
declare(strict_types=1);

/**
 * VAYUMA community feed — source registry (code defaults).
 *
 * These rows are inserted ONLY when missing from feed_sources. After that the
 * database is the authority for policy_status, auto_publish, daily_cap and
 * enabled. auto_publish is 0 for every row here: feed_items are not read by any public
 * Community surface, and no automated publication is authorised. Editing this file does not change a live source.
 *
 * Licence basis (checked 2026-12-28):
 *  - OpenAlex: data released under CC0 (openalex-docs license.md).
 *  - Crossref: bibliographic metadata is facts/CC0; abstracts are publisher
 *    copyright, so the parser never stores them.
 *  - RSS sources: verified live, metadata-only attribution tier in the
 *    repository's scripts/community_seed_pipeline/sources.json.
 *
 * Volume: caps are ceilings. Actual daily volume is whatever the upstream
 * publishes that day, after de-duplication.
 */

$approvedTerms = '2026-12-28 00:00:00';

return [
    // Metadata-only RSS/Atom publishers. Held as pending_review until the owner
    // approves each source; nothing from these shows to users before that.
    [
        'source_key' => 'fao_newsroom_rss',
        'display_name' => 'FAO Newsroom',
        'connector_type' => 'rss',
        'endpoint_url' => 'https://www.fao.org/feeds/fao-newsroom-rss',
        'page_size' => 100, 'max_pages' => 1,
        'terms_reviewed_at' => null,
        'policy_status' => 'pending', 'auto_publish' => 0,
        'default_image_rights' => 'unverified',
        'daily_cap' => 150, 'rate_limit_rpm' => 20, 'enabled' => 1,
    ],
    [
        'source_key' => 'cgiar_news_rss',
        'display_name' => 'CGIAR',
        'connector_type' => 'rss',
        'endpoint_url' => 'https://www.cgiar.org/rss.xml',
        'page_size' => 100, 'max_pages' => 1,
        'terms_reviewed_at' => null,
        'policy_status' => 'pending', 'auto_publish' => 0,
        'default_image_rights' => 'unverified',
        'daily_cap' => 150, 'rate_limit_rpm' => 20, 'enabled' => 1,
    ],
    [
        'source_key' => 'ilri_news_rss',
        'display_name' => 'ILRI',
        'connector_type' => 'rss',
        'endpoint_url' => 'https://www.ilri.org/rss',
        'page_size' => 100, 'max_pages' => 1,
        'terms_reviewed_at' => null,
        'policy_status' => 'pending', 'auto_publish' => 0,
        'default_image_rights' => 'unverified',
        'daily_cap' => 100, 'rate_limit_rpm' => 20, 'enabled' => 1,
    ],
    [
        'source_key' => 'kilimo_news_rss',
        'display_name' => 'Kilimo (Ministry of Agriculture, Kenya)',
        'connector_type' => 'rss',
        'endpoint_url' => 'https://kilimo.go.ke/feed/',
        'page_size' => 100, 'max_pages' => 1,
        'terms_reviewed_at' => null,
        'policy_status' => 'pending', 'auto_publish' => 0,
        'default_image_rights' => 'unverified',
        'daily_cap' => 100, 'rate_limit_rpm' => 20, 'enabled' => 1,
    ],
    [
        'source_key' => 'safic_strathmore_rss',
        'display_name' => 'SAFIC, Strathmore University',
        'connector_type' => 'rss',
        'endpoint_url' => 'https://safic.strathmore.edu/feed/',
        'page_size' => 100, 'max_pages' => 1,
        'terms_reviewed_at' => null,
        'policy_status' => 'pending', 'auto_publish' => 0,
        'default_image_rights' => 'unverified',
        'daily_cap' => 80, 'rate_limit_rpm' => 20, 'enabled' => 1,
    ],
    [
        'source_key' => 'asareca_rss',
        'display_name' => 'ASARECA',
        'connector_type' => 'rss',
        'endpoint_url' => 'https://www.asareca.org/feed/',
        'page_size' => 100, 'max_pages' => 1,
        'terms_reviewed_at' => null,
        'policy_status' => 'pending', 'auto_publish' => 0,
        'default_image_rights' => 'unverified',
        'daily_cap' => 80, 'rate_limit_rpm' => 20, 'enabled' => 1,
    ],
    // Open scholarly metadata, pre-approved by the owner for auto-publish.
    [
        'source_key' => 'openalex_agriculture_ke',
        'display_name' => 'OpenAlex',
        'connector_type' => 'openalex',
        'endpoint_url' => 'https://api.openalex.org/works?search=agriculture%20kenya%20climate&sort=publication_date:desc&select=id,doi,title,publication_date,primary_location',
        'page_size' => 200, 'max_pages' => 4,
        'terms_reviewed_at' => $approvedTerms,
        'policy_status' => 'approved', 'auto_publish' => 0,
        'default_image_rights' => 'none',
        'daily_cap' => 350, 'rate_limit_rpm' => 60, 'enabled' => 1,
    ],
    [
        'source_key' => 'crossref_agronomy',
        'display_name' => 'Crossref',
        'connector_type' => 'crossref',
        'endpoint_url' => 'https://api.crossref.org/works?query=crop+yield+soil+irrigation&sort=published&order=desc',
        'page_size' => 200, 'max_pages' => 4,
        'terms_reviewed_at' => $approvedTerms,
        'policy_status' => 'approved', 'auto_publish' => 0,
        'default_image_rights' => 'none',
        'daily_cap' => 380, 'rate_limit_rpm' => 50, 'enabled' => 1,
    ],
];
