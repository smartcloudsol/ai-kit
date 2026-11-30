<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
define('DB_NAME', 'knowledge-sync-fixture');
function wp_cache_delete(string $key, string $group): bool { return true; }
function wp_salt(string $scheme): string { return 'knowledge-sync-fixture-salt'; }

final class WP_Post
{
    public string $post_excerpt = '';
    public int $post_parent = 0;
    public string $post_password = '';
    public function __construct(
        public int $ID,
        public string $post_type,
        public string $post_status
    ) {
    }
}

final class WP_Taxonomy
{
    public function __construct(
        public bool $public = true,
        public bool $hierarchical = false
    ) {
    }
}

final class KnowledgeSyncTestOverrideRepository
{
    public function get(int $post_id, string $doc_id, string $section_id): ?object
    {
        $GLOBALS['last_override_identity'] = [$post_id, $doc_id, $section_id];
        return (object) ['locked' => false, 'override_meta_json' => json_encode(
            $GLOBALS['test_override_metadata'] ?? ['postUrl' => 'https://authored.example.com/base']
        )];
    }
}
class_alias(KnowledgeSyncTestOverrideRepository::class, 'SmartCloud\\WPSuite\\AiKit\\KnowledgeBase\\KBOverrideRepository');

final class KnowledgeSyncTestWpdb
{
    public string $prefix = 'wp_';
    public string $posts = 'wp_posts';
    public string $options = 'wp_options';
    public string $term_relationships = 'wp_term_relationships';
    /** @var list<array<int, mixed>> */
    public array $preparedArguments = [];
    /** @var list<string> */
    public array $preparedQueries = [];
    public int $queryCount = 0;

    public function prepare(string $query, mixed ...$arguments): string
    {
        if (str_contains($query, '_LOCK(')) return $query;
        $this->preparedArguments[] = $arguments;
        $this->preparedQueries[] = $query;
        return $query;
    }

    public function query(string $query): int|false
    {
        unset($query);
        $this->queryCount++;
        return 1;
    }

    public function get_row(string $query): ?object
    {
        if (isset($GLOBALS['test_db_row_resolver'])) {
            return ($GLOBALS['test_db_row_resolver'])($query, end($this->preparedArguments));
        }
        unset($query);
        return $GLOBALS['test_db_row'] ?? null;
    }

    public function get_col(string $query): array
    {
        if (isset($GLOBALS['test_db_columns_resolver'])) {
            return ($GLOBALS['test_db_columns_resolver'])($query, end($this->preparedArguments));
        }
        unset($query);
        return $GLOBALS['test_db_columns'] ?? [];
    }

    public function get_var(string $query): mixed
    {
        if (str_contains($query, 'GET_LOCK(')) return ($GLOBALS['test_configuration_lock_busy'] ?? false) ? '0' : '1';
        if (str_contains($query, 'RELEASE_LOCK(')) return '1';
        unset($query);
        return $GLOBALS['test_db_value'] ?? null;
    }

    public function get_results(string $query): array
    {
        unset($query);
        return $GLOBALS['test_db_results'] ?? [];
    }
}

$options = [];
$post_type_objects = [
    'post' => (object) ['public' => true, 'publicly_queryable' => true, '_builtin' => true],
    'page' => (object) ['public' => true, 'publicly_queryable' => false, '_builtin' => true],
    'private_note' => (object) ['public' => false, 'publicly_queryable' => false, '_builtin' => false],
];
$posts = [];
$taxonomy_terms = [];
$wpdb = new KnowledgeSyncTestWpdb();
$cron_schedule = false;
$cron_next = false;
$cron_clear_count = 0;

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function get_option(string $name, mixed $default = false): mixed
{
    global $options;
    return $options[$name] ?? $default;
}

function update_option(string $name, mixed $value, ?bool $autoload = null): bool
{
    global $options;
    unset($autoload);
    $options[$name] = $value;
    return true;
}

function delete_option(string $name): bool
{
    global $options;
    unset($options[$name]);
    return true;
}

function sanitize_key(string $value): string
{
    return preg_replace('/[^a-z0-9_-]/', '', strtolower($value)) ?? '';
}

function absint(mixed $value): int
{
    return abs((int) $value);
}

function is_multisite(): bool
{
    return false;
}

function current_time(string $type, bool $gmt = false): string
{
    unset($type, $gmt);
    return '2026-09-02 08:00:00';
}

function add_action(string $hook, callable $callback, int $priority = 10, int $accepted_args = 1): void
{
    unset($hook, $callback, $priority, $accepted_args);
}

function do_action(string $hook, mixed ...$args): void
{
    if (isset($GLOBALS['test_action_handler'])) {
        ($GLOBALS['test_action_handler'])($hook, $args);
    }
    unset($hook, $args);
}

function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
{
    if (isset($GLOBALS['test_vocabulary_filter']) && in_array($hook, ['smartcloud_ai_kit_knowledge_sync_transport_available', 'smartcloud_ai_kit_knowledge_sync_dispatch_vocabulary'], true)) {
        return ($GLOBALS['test_vocabulary_filter'])($hook, $value, $args);
    }
    if (isset($GLOBALS['test_dispatch_error'])) {
        if ($hook === 'smartcloud_ai_kit_knowledge_sync_transport_available') {
            return true;
        }
        if ($hook === 'smartcloud_ai_kit_knowledge_sync_dispatch_batch') {
            throw $GLOBALS['test_dispatch_error'];
        }
    }
    unset($hook);
    $state = $GLOBALS['release_gate_provider_state'] ?? $value;
    $query = is_array($args[0] ?? null) ? $args[0] : [];
    if (is_array($state) && is_string($query['consumerId'] ?? null)) {
        $state['verifiedReleases'] = array_values(array_filter(
            $state['verifiedReleases'] ?? [],
            static fn(array $release): bool => ($release['consumerId'] ?? '') === $query['consumerId']
        ));
    }
    return $state;
}

function __(string $text, string $domain = 'default'): string
{
    unset($domain);
    return $text;
}

function wp_get_schedule(string $hook, array $args = array()): string|false
{
    global $cron_schedule;
    unset($hook, $args);
    return $cron_schedule;
}

function wp_next_scheduled(string $hook, array $args = array()): int|false
{
    global $cron_next;
    unset($hook, $args);
    return $cron_next;
}

function wp_schedule_event(int $timestamp, string $recurrence, string $hook, array $args = array()): bool
{
    global $cron_schedule, $cron_next;
    unset($hook, $args);
    $cron_schedule = $recurrence;
    $cron_next = $timestamp;
    return true;
}

function wp_clear_scheduled_hook(string $hook, array $args = array(), bool $wp_error = false): int|false
{
    global $cron_schedule, $cron_next, $cron_clear_count;
    unset($hook, $args, $wp_error);
    $cron_schedule = false;
    $cron_next = false;
    $cron_clear_count++;
    return 1;
}

function wp_json_encode(mixed $value, int $flags = 0): string|false
{
    return json_encode($value, $flags);
}

function wp_is_post_revision(int $post_id): bool
{
    unset($post_id);
    return false;
}

function wp_is_post_autosave(int $post_id): bool
{
    unset($post_id);
    return false;
}

function get_current_blog_id(): int
{
    return 1;
}

function get_post_type_object(string $post_type): ?object
{
    global $post_type_objects;
    return $post_type_objects[$post_type] ?? null;
}

function is_post_type_viewable(object $post_type): bool
{
    return !empty($post_type->publicly_queryable) ||
        (!empty($post_type->_builtin) && !empty($post_type->public));
}

function get_post(int $post_id): ?WP_Post
{
    global $posts;
    return $posts[$post_id] ?? null;
}

function get_taxonomy(string $taxonomy): ?WP_Taxonomy
{
    return match ($taxonomy) {
        'category' => new WP_Taxonomy(true, true),
        'post_tag' => new WP_Taxonomy(true, false),
        default => null,
    };
}

function get_terms(array $arguments): array
{
    global $taxonomy_terms;
    $terms = $taxonomy_terms[(string) ($arguments['taxonomy'] ?? '')] ?? [];
    $offset = (int) ($arguments['offset'] ?? 0);
    $number = (int) ($arguments['number'] ?? count($terms));
    return array_slice($terms, $offset, $number);
}

function wp_get_object_terms(int $id, string $taxonomy): array {
    return $GLOBALS['assigned_category_terms'] ?? [];
}
function get_term(int $id, string $taxonomy): ?object {
    foreach ($GLOBALS['taxonomy_terms'][$taxonomy] ?? [] as $term) {
        if ($term->term_id === $id) return $term;
    }
    return null;
}

function is_wp_error(mixed $value): bool
{
    unset($value);
    return false;
}

function sanitize_text_field(string $value): string
{
    return trim(strip_tags($value));
}

function get_permalink(WP_Post $post): string
{
    if (isset($GLOBALS['test_permalink'])) {
        return $GLOBALS['test_permalink'];
    }
    return "https://example.com/{$post->post_type}/{$post->ID}/";
}

function wp_parse_url(string $url): array|false { return parse_url($url); }
function wp_strip_all_tags(string $value): string { return strip_tags($value); }
function get_the_title(WP_Post $post): string { return 'Generated title'; }
function get_the_excerpt(WP_Post $post): string { return 'Generated excerpt'; }

function wp_generate_uuid4(): string
{
    static $sequence = 0;
    $sequence++;
    return '00000000-0000-4000-8000-' . str_pad((string) $sequence, 12, '0', STR_PAD_LEFT);
}

require_once __DIR__ . '/../admin/php/kb/knowledge-sync.php';
require_once __DIR__ . '/../admin/php/kb/knowledge-sync-runtime.php';

use SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncCapture;
use SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncOutboxRepository;
use SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncPolicyStore;
use SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncRetryPolicy;
use SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncSettingsStore;
use SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncVocabularyService;

$policies = new KnowledgeSyncPolicyStore();
$outbox = new KnowledgeSyncOutboxRepository();
$capture = new KnowledgeSyncCapture($policies, $outbox);

$draft = new WP_Post(42, 'post', 'draft');
$published = new WP_Post(42, 'post', 'publish');
$posts[42] = $published;
$capture->onAfterInsertPost(42, $draft, false, null);
expect($wpdb->queryCount === 0, 'Draft creation must not create outbox work.');

$policy = $policies->saveForPostType('post', [
    'enabled' => true,
    'reviewPolicy' => 'wordpress-publish-is-approval',
    'includeTaxonomies' => ['post_tag', 'category', 'category'],
]);
expect($policy['includeTaxonomies'] === ['category', 'post_tag'], 'Taxonomy scope must be normalized.');
expect(strlen($policies->fingerprint($policy)) === 64, 'Policy fingerprint must be a SHA-256 digest.');
expect(KnowledgeSyncRetryPolicy::delaySeconds(1) === 30, 'First retry delay must be 30 seconds.');
expect(KnowledgeSyncRetryPolicy::delaySeconds(20, 30) === 3630, 'Retry delay must be bounded at one hour plus bounded jitter.');
$strict_policy_rejected = false;
try {
    $policies->saveForPostType('post', [
        'enabled' => true,
        'reviewPolicy' => 'wordpress-publish-is-approval',
        'objectKey' => 'documents/unsafe.md',
    ]);
} catch (InvalidArgumentException) {
    $strict_policy_rejected = true;
}
expect($strict_policy_rejected, 'Policy input must reject caller-selected storage keys and unknown fields.');

$settings = new KnowledgeSyncSettingsStore();
expect($settings->get()['includeSubsites'] === false, 'Subsite following must default to disabled.');
expect($settings->get()['syncIntervalMinutes'] === 5, 'Knowledge sync must preserve the five-minute default interval.');
$saved_settings = $settings->save(['syncIntervalMinutes' => 60]);
expect($saved_settings['syncIntervalMinutes'] === 60, 'Knowledge sync interval must be configurable in minutes.');
$saved_settings = $settings->save(['syncIntervalMinutes' => 2000]);
expect($saved_settings['syncIntervalMinutes'] === 1440, 'Knowledge sync interval must be bounded to one day.');
$settings->save(['syncIntervalMinutes' => 60]);
$runtime = new \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncRuntime();
$cron_schedules = $runtime->addCronSchedule(array());
expect(
    ($cron_schedules['smartcloud_ai_kit_knowledge_sync_60_minutes']['interval'] ?? 0) === 3600,
    'The configured interval must be registered as the WordPress cron recurrence.'
);
$runtime->ensureScheduled();
expect($cron_schedule === 'smartcloud_ai_kit_knowledge_sync_60_minutes', 'The runner must use the configured recurrence.');
expect(is_int($cron_next) && $cron_next >= time() + 3599, 'The first automatic run must wait for the configured interval.');
$settings->save(['syncIntervalMinutes' => 120]);
$runtime->ensureScheduled();
expect($cron_clear_count === 1, 'Changing the interval must clear the previous recurrence.');
expect($cron_schedule === 'smartcloud_ai_kit_knowledge_sync_120_minutes', 'Changing the interval must reschedule the runner.');
$subsite_setting_rejected = false;
try {
    $settings->save(['includeSubsites' => true]);
} catch (InvalidArgumentException) {
    $subsite_setting_rejected = true;
}
expect($subsite_setting_rejected, 'A non-multisite installation must reject subsite following.');

$capture->onAfterInsertPost(42, $published, true, $draft);
expect($wpdb->queryCount === 1, 'Draft to publish must enqueue one desired-state upsert.');
$publish_args = $wpdb->preparedArguments[0];
expect($publish_args[5] === 'upsert', 'Published content must request an upsert.');
expect($publish_args[6] === 'pending', 'Approved publish must be pending, not blocked.');

$capture->onAfterInsertPost(42, $published, true, $published);
expect($wpdb->queryCount === 2, 'A published update must advance the same desired-state row.');

$capture->onSetObjectTerms(42, [], [11], 'post_tag', false, []);
expect($wpdb->queryCount === 3, 'A selected taxonomy change on public content must enqueue an upsert.');
$capture->onSetObjectTerms(42, [], [11], 'unselected_taxonomy', false, []);
expect($wpdb->queryCount === 3, 'An unselected taxonomy must not enqueue knowledge-sync work.');

$capture->onAfterInsertPost(42, $draft, true, $published);
$unpublish_args = $wpdb->preparedArguments[3];
expect($unpublish_args[5] === 'delete', 'Unpublish must request a delete tombstone.');

$policies->saveForPostType('post', [
    'enabled' => true,
    'reviewPolicy' => 'manual-kb-review',
]);
$capture->onAfterInsertPost(42, $published, true, $draft);
$manual_args = $wpdb->preparedArguments[4];
expect($manual_args[6] === 'blocked', 'Manual-review upserts must remain blocked.');
expect($manual_args[9] === 'manual_review_required', 'Blocked work must retain an actionable reason.');

$policies->saveForPostType('private_note', [
    'enabled' => true,
    'reviewPolicy' => 'wordpress-publish-is-approval',
]);
$capture->onAfterInsertPost(51, new WP_Post(51, 'private_note', 'publish'), true, null);
expect($wpdb->queryCount === 5, 'Non-public post types must not create knowledge-sync work.');

$policies->saveForPostType('page', [
    'enabled' => true,
    'reviewPolicy' => 'wordpress-publish-is-approval',
]);
$page = new WP_Post(52, 'page', 'publish');
$posts[52] = $page;
$capture->onAfterInsertPost(52, $page, true, null);
expect($wpdb->queryCount === 6, 'The built-in publicly viewable page type must create knowledge-sync work.');

$taxonomy_terms['post_tag'] = [(object) [
    'term_id' => 7,
    'slug' => 'ai-kit',
    'name' => 'AI Kit',
    'parent' => 0,
]];
$policies->saveForPostType('post', [
    'enabled' => true,
    'reviewPolicy' => 'wordpress-publish-is-approval',
    'includeTaxonomies' => ['post_tag'],
]);
$options['smartcloud_ai_kit_kb_sync_vocabulary_state'] = [
    'sourceVersion' => 4,
    'namespaces' => [
        'post_tag' => [[
            'slug' => 'ai-kit',
            'label' => 'AI kit',
        ]],
    ],
];
$metadata_diff = (new KnowledgeSyncVocabularyService())->metadataDiff();
expect($metadata_diff['status'] === 'changed', 'A display-label change must make the metadata diff dirty.');
expect($metadata_diff['additions'] === [], 'A display-label change must not be reported as an addition.');
expect($metadata_diff['removals'] === [], 'A display-label change must not be reported as a removal.');
expect($metadata_diff['changes'] === [[
    'namespace' => 'post_tag',
    'slug' => 'ai-kit',
    'fromLabel' => 'AI kit',
    'toLabel' => 'AI Kit',
    'fromParentSlug' => null,
    'toParentSlug' => null,
]], 'A display-label change must preserve its before and after values.');

$taxonomy_terms['category'] = [
    (object) ['term_id' => 10, 'slug' => 'company', 'name' => 'Company', 'parent' => 0],
    (object) ['term_id' => 11, 'slug' => 'about-wp-suite', 'name' => 'About WP Suite', 'parent' => 10],
    (object) ['term_id' => 12, 'slug' => 'history', 'name' => 'History', 'parent' => 11],
];
$policies->saveForPostType('post', [
    'enabled' => true,
    'reviewPolicy' => 'wordpress-publish-is-approval',
    'includeTaxonomies' => ['category'],
]);
$category_namespace = (new KnowledgeSyncVocabularyService())->desiredNamespaces()['category'] ?? [];
expect($category_namespace === [
    ['slug' => 'about-wp-suite', 'label' => 'About WP Suite', 'parentSlug' => 'company'],
    ['slug' => 'company', 'label' => 'Company'],
    ['slug' => 'history', 'label' => 'History', 'parentSlug' => 'about-wp-suite'],
], 'Hierarchical taxonomies must retain every direct parent slug.');

$metadata_class = \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncDocumentMetadata::class;
$baseline_class = \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncBaselineService::class;
expect($metadata_class::resolve($published)['canonicalUrl'] === 'https://authored.example.com/base', 'Persisted metadata overrides apply even when markdown is unlocked.');
expect($GLOBALS['last_override_identity'] === [42, 'post-42/base', 'main'], 'Auto sync must read the same base document override row as manual publishing.');
$before_fingerprint = $baseline_class::serializerFingerprint();
$GLOBALS['test_permalink'] = 'https://dev.example.com/blog/post/?preview=no#section';
$options['smartcloud_ai_kit_kb_base_url_override'] = 'https://www.example.com/root/';
$metadata = $metadata_class::resolve($published, []);
expect($metadata['canonicalUrl'] === 'https://www.example.com/root/blog/post/?preview=no#section', 'Global URL override must preserve path, query, and fragment.');
expect($baseline_class::serializerFingerprint() !== $before_fingerprint, 'URL settings changes must invalidate already-ready baselines.');
$metadata = $metadata_class::resolve($published, [
    'postUrl' => 'https://custom.example.org/authored?x=1#part',
    'title' => 'Authored title', 'description' => 'Authored description',
    'category' => 'Solutions', 'subcategory' => 'Solution Guide', 'tags' => ['Authored tag'],
]);
expect($metadata['canonicalUrl'] === 'https://custom.example.org/authored?x=1#part', 'Explicit source URL must take precedence without rewriting.');
expect($metadata['title'] === 'Authored title' && $metadata['excerpt'] === 'Authored description', 'Authored title and description must override generated values.');
expect($metadata['classification'] === ['category' => 'Solutions', 'subcategory' => 'Solution Guide', 'tags' => ['Authored tag']], 'Classification overrides must be independent from WordPress terms.');
$metadata = $metadata_class::resolve($published, ['postUrl' => ' ', 'title' => '', 'description' => '', 'category' => '', 'tags' => []]);
expect($metadata['title'] === 'Generated title' && $metadata['excerpt'] === 'Generated excerpt', 'Blank text overrides must fall back to generated metadata.');
expect($metadata['canonicalUrl'] === 'https://www.example.com/root/blog/post/?preview=no#section', 'Blank source URL must fall back to global override.');
expect($metadata['classification'] === ['tags' => []], 'Explicit empty tags must preserve manual clearing semantics.');
unset($options['smartcloud_ai_kit_kb_base_url_override']);
expect($metadata_class::resolve($published, [])['canonicalUrl'] === $GLOBALS['test_permalink'], 'Without either override use the original permalink.');
unset($GLOBALS['test_permalink']);

$posts[42] = $published;
$before_queries = $wpdb->queryCount;
$capture->onBaseMetadataChanged(42, 'post-42/base', 'main');
expect($wpdb->queryCount === $before_queries + 1, 'Metadata-only edits must enqueue eligible published sources.');
$policies->saveForPostType('post', ['enabled' => true, 'reviewPolicy' => 'manual-kb-review']);
$capture->onBaseMetadataChanged(42, 'post-42/base', 'main');
$last_args = end($wpdb->preparedArguments);
expect($last_args[6] === 'blocked' && $last_args[9] === 'manual_review_required', 'Metadata changes must preserve manual approval requirements.');
$before_queries = $wpdb->queryCount;
$capture->onBaseMetadataChanged(42, 'post-42/other', 'main');
$posts[42] = $draft;
$capture->onBaseMetadataChanged(42, 'post-42/base', 'main');
$posts[51] = new WP_Post(51, 'private_note', 'publish');
$capture->onBaseMetadataChanged(51, 'post-51/base', 'main');
$posts[42] = $published;
$policies->saveForPostType('post', ['enabled' => false]);
$capture->onBaseMetadataChanged(42, 'post-42/base', 'main');
expect($wpdb->queryCount === $before_queries, 'Separate documents, drafts, private types and disabled policies must not enqueue base sync.');

$invalid_gate_rejected = false;
try {
    $settings->save(['publicReleaseGate' => 'unknown-provider']);
} catch (InvalidArgumentException) {
    $invalid_gate_rejected = true;
}
expect($invalid_gate_rejected, 'Unknown public release gate providers must be rejected.');

$before_queries = $wpdb->queryCount;
$gated_settings = $settings->save(['publicReleaseGate' => 'static-publisher']);
expect($gated_settings['publicReleaseGate'] === 'static-publisher', 'Static Publisher release gating must be explicitly selectable.');
expect($wpdb->queryCount === $before_queries + 1, 'Enabling the gate must fail-close already-active outbox rows.');
$transition_query = end($wpdb->preparedQueries);
expect(str_contains($transition_query, "WHERE state <> 'complete'"), 'The enable transition must preserve completed rows.');
expect(str_contains($transition_query, 'desired_publisher_sequence = NULL'), 'The enable transition must await an authoritative cutoff.');

$GLOBALS['release_gate_provider_state'] = [
    'contractVersion' => 1,
    'provider' => 'smartcloud-static-publisher',
    'available' => true,
    'configuredConsumerIds' => ['content-sync:production'],
    'lastPostEventSequence' => 73,
    'verifiedReleases' => [[
        'consumerId' => 'content-sync:production',
        'rootBlogId' => 1,
        'includeSubsites' => false,
        'scopeFingerprint' => str_repeat('a', 64),
        'baselineId' => str_repeat('b', 64),
        'committedSequence' => 70,
        'postTypes' => ['post'],
        'acknowledgedGmt' => '2026-09-14T08:00:00Z',
    ]],
];
$release_cursor = (object) [
    'consumer_id' => 'content-sync:production',
    'scope_fingerprint' => str_repeat('a', 64),
    'baseline_id' => str_repeat('b', 64),
    'verified_sequence' => 70,
];
$gate_class = \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncPublicReleaseGate::class;
expect(
    $gate_class::postCoveredByCursor(1, 'post', 42, $release_cursor) === false,
    'A post journaled after the verified publish cursor must not enter the baseline early.'
);
$GLOBALS['release_gate_provider_state']['lastPostEventSequence'] = 69;
expect(
    $gate_class::postCoveredByCursor(1, 'post', 42, $release_cursor) === true,
    'A post at or before the verified publish cursor may enter the baseline.'
);
$GLOBALS['release_gate_provider_state']['lastPostEventSequence'] = 0;
expect(
    $gate_class::postCoveredByCursor(1, 'post', 42, $release_cursor) === true,
    'A post predating the retained journal is covered by the verified full baseline.'
);
$GLOBALS['release_gate_provider_state']['lastPostEventSequence'] = 73;
$policies->saveForPostType('post', ['enabled' => true, 'reviewPolicy' => 'wordpress-publish-is-approval']);
$capture->onAfterInsertPost(42, $published, true, $published);
$gated_args = end($wpdb->preparedArguments);
expect($gated_args[10] === 1, 'Content-bound work must record that public release eligibility is required.');
expect($gated_args[11] === 'content-sync:production', 'Desired work must bind to the selected publisher consumer.');
expect($gated_args[12] === '73', 'Desired work must retain the publisher journal sequence.');

$GLOBALS['release_gate_provider_state']['verifiedReleases'][] = array_merge(
    $GLOBALS['release_gate_provider_state']['verifiedReleases'][0],
    ['consumerId' => 'content-sync:staging']
);
$GLOBALS['release_gate_provider_state']['configuredConsumerIds'][] = 'content-sync:staging';
$capture->onAfterInsertPost(42, $published, true, $published);
$ambiguous_args = end($wpdb->preparedArguments);
expect($ambiguous_args[11] === '' && $ambiguous_args[12] === '', 'Ambiguous publisher consumers must fail closed.');

$capture->onBaseMetadataChanged(42, 'post-42/base', 'main');
$metadata_args = end($wpdb->preparedArguments);
expect($metadata_args[10] === 0, 'AI-only metadata for an existing public URL may remain ungated.');

$outbox->claimBatch(25, 300, 'gate-test', null, null, true);
$claim_query = end($wpdb->preparedQueries);
expect(str_contains($claim_query, 'rc.consumer_id = o.desired_publisher_consumer_id'), 'A gated claim must bind its cutoff to the exact publisher consumer.');
expect(str_contains($claim_query, 'rc.verified_sequence >= o.desired_publisher_sequence'), 'A gated claim must require a verified cutoff at or beyond the desired event.');

$GLOBALS['release_gate_provider_state']['verifiedReleases'] = [
    $GLOBALS['release_gate_provider_state']['verifiedReleases'][0],
];
$GLOBALS['release_gate_provider_state']['configuredConsumerIds'] = ['content-sync:production'];
$gate_state = \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncPublicReleaseGate::refresh(1, ['post']);
expect($gate_state['configured'] === true, 'Exactly one verified consumer covering the complete policy scope must configure the gate.');
$GLOBALS['release_gate_provider_state']['verifiedReleases'][] = array_merge(
    $GLOBALS['release_gate_provider_state']['verifiedReleases'][0],
    ['consumerId' => 'content-sync:staging']
);
$GLOBALS['release_gate_provider_state']['configuredConsumerIds'][] = 'content-sync:staging';
\SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncPublicReleaseGate::clearSelection();
$gate_state = \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncPublicReleaseGate::refresh(1, ['post']);
expect($gate_state['configured'] === false, 'Multiple unselected consumers covering the same scope must fail closed.');
expect($gate_state['reason'] === 'ambiguous-content-sync-consumer', 'Ambiguous coverage must expose an actionable status reason.');
unset($GLOBALS['release_gate_provider_state']['configuredConsumerIds']);
$gate_state = \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncPublicReleaseGate::refresh(1, ['post']);
expect($gate_state['configured'] === false, 'An older provider without active-consumer discovery must fail closed.');
expect($gate_state['reason'] === 'provider-release-contract-incomplete', 'An incomplete provider contract must be visible in status.');
$GLOBALS['release_gate_provider_state']['configuredConsumerIds'] = [];
$gate_state = \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncPublicReleaseGate::refresh(1, ['post']);
expect($gate_state['reason'] === 'content-sync-consumer-not-configured', 'An empty active-consumer list must report missing content-sync configuration.');

$GLOBALS['test_db_results'] = [(object) [
    'blog_id' => 1,
    'post_type' => 'post',
    'consumer_id' => 'content-sync:production',
]];
\SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncPublicReleaseGate::selectConsumer('content-sync:production');
$GLOBALS['release_gate_provider_state']['configuredConsumerIds'] = ['content-sync:staging'];
$gate_state = \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncPublicReleaseGate::refresh(1, ['post']);
expect($gate_state['configured'] === false, 'Removing the selected active consumer must fail closed.');
expect($gate_state['reason'] === 'selected-consumer-no-longer-configured', 'A removed selection must expose its dedicated status reason.');
$GLOBALS['test_db_results'] = [];
$gate_state = \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncPublicReleaseGate::refresh(1, ['post']);
expect($gate_state['reason'] === 'selected-consumer-no-longer-configured', 'A removed selection must not fall back to another historical consumer on a later run.');
unset($GLOBALS['test_db_results']);

echo "Knowledge-sync policy and outbox capture tests passed.\n";

// Full paths come from ancestors, independent of redundant direct assignments.
$path_class = \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncCategoryPaths::class;
$taxonomy_terms['category'] = [
    (object) ['term_id' => 10, 'name' => 'Doctors', 'parent' => 0, 'slug' => 'doctors'],
    (object) ['term_id' => 11, 'name' => 'Specialists', 'parent' => 10, 'slug' => 'specialists'],
    (object) ['term_id' => 12, 'name' => 'Digestive', 'parent' => 11, 'slug' => 'digestive'],
    (object) ['term_id' => 20, 'name' => 'Programs', 'parent' => 0, 'slug' => 'programs'],
    (object) ['term_id' => 21, 'name' => 'Gut', 'parent' => 20, 'slug' => 'gut'],
];
$assigned_category_terms = [$taxonomy_terms['category'][2]];
$one = $path_class::classify(42, ['category'], ['tags' => []]);
expect($one['classification'] === ['tags' => [], 'categoryPaths' => ['Doctors', 'Doctors/Specialists', 'Doctors/Specialists/Digestive'], 'category' => 'Doctors', 'subcategory' => 'Specialists'], 'Three-level ancestry must retain every prefix, legacy first two levels and explicit empty tags.');
$assigned_category_terms = [$taxonomy_terms['category'][2], $taxonomy_terms['category'][0], $taxonomy_terms['category'][4]];
$many = $path_class::classify(42, ['category'], []);
expect($many['classification']['categoryPaths'] === ['Doctors', 'Doctors/Specialists', 'Doctors/Specialists/Digestive', 'Programs', 'Programs/Gut'], 'Multiple branches and redundant direct parents must be unique.');
expect($many['warnings'] === ['category_primary_recommended'], 'Ambiguous primary branch must be diagnosed.');
$assigned_category_terms = array_reverse($assigned_category_terms);
expect(hash('sha256', json_encode($many)) === hash('sha256', json_encode($path_class::classify(42, ['category'], []))), 'Assignment ordering must not change canonical classification hash.');
$authored = $path_class::classify(42, ['category'], ['category' => 'Authored', 'subcategory' => 'Leaf']);
expect($authored['classification']['category'] === 'Authored' && in_array('Authored/Leaf', $authored['classification']['categoryPaths'], true), 'Authored primary must remain a separate valid branch.');
$expect_path_error = static function (string $code, callable $operation): void {
    try { $operation(); } catch (\SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncProjectionException $error) {
        expect($error->error_code === $code, 'Unexpected path failure code: ' . $error->error_code);
        return;
    }
    throw new RuntimeException('Expected category path failure: ' . $code);
};
$expect_path_error('category_primary_ambiguous', static fn() => $path_class::classify(42, ['category'], ['subcategory' => 'Authored']));
$assigned_category_terms = [$taxonomy_terms['category'][2]];
$inferred = $path_class::classify(42, ['category'], ['subcategory' => 'Authored']);
expect($inferred['classification']['category'] === 'Doctors', 'Subcategory-only override must infer the sole root.');
$expect_path_error('category_path_invalid', static fn() => $path_class::classify(42, ['category'], ['category' => 'Invalid/Name']));
$expect_path_error('category_path_too_large', static fn() => $path_class::classify(42, [], ['category' => str_repeat('á', 129)]));
$taxonomy_terms['category'][0]->parent = 12;
$expect_path_error('taxonomy_parent_invalid', static fn() => $path_class::classify(42, ['category'], []));
$taxonomy_terms['category'][0]->parent = 999;
$expect_path_error('taxonomy_parent_invalid', static fn() => $path_class::classify(42, ['category'], []));
$taxonomy_terms['category'][0]->parent = 0;


$taxonomy_terms['category'][0]->name = '';
$expect_path_error('category_path_invalid', static fn() => $path_class::classify(42, ['category'], []));
$taxonomy_terms['category'][0]->name = 'Doctors';
$policies->saveForPostType('post', ['enabled' => true, 'reviewPolicy' => 'wordpress-publish-is-approval', 'includeTaxonomies' => ['category']]);
$before = $baseline_class::serializerFingerprint();
$taxonomy_terms['category'][0]->name = 'Clinicians';
expect($baseline_class::serializerFingerprint() !== $before, 'Ancestor rename must invalidate content baselines.');
echo "Category path classification tests passed.\n";
$assigned_category_terms = [];
for ($i = 1; $i <= 101; $i++) {
    $assigned_category_terms[] = (object) ['term_id' => $i, 'name' => 'Root ' . $i, 'parent' => 0, 'slug' => 'root-' . $i];
}
$expect_path_error('category_paths_too_many', static fn() => $path_class::classify(42, ['category'], []));

final class CategoryPathTestTransport {
    public static bool $enabled = false;
    public static bool $privateArticles = false;
    public static array $recoveryPages = [];
    public static function create(): self { return new self(); }
    public function verifyStatus(?string $cursor, int $limit): array {
        expect($limit === 100, 'Version recovery must fetch a bounded manifest page.');
        return ['manifest' => self::$recoveryPages[$cursor ?? '']];
    }
    public function supportsTaxonomyPaths(): bool { return self::$enabled; }
    public function supportsCommercePrivateArticles(): bool { return self::$privateArticles; }
    public function supportsStructuredContent(): bool
    {
        $capability = $GLOBALS['structured_test_capability'] ?? [];
        return ($capability['status'] ?? '') === 'verified' && is_int($capability['version'] ?? null) && $capability['version'] >= 1;
    }
    public function supportsStructuredContentDocument(): bool
    {
        $capability = $GLOBALS['structured_test_capability'] ?? [];
        return $this->supportsStructuredContent() && is_int($capability['documentVersion'] ?? null) && $capability['documentVersion'] >= 1;
    }
    public function supportsStructuredContentTextFormats(): bool
    {
        $capability = $GLOBALS['structured_test_capability'] ?? [];
        return $this->supportsStructuredContent() && is_int($capability['textFormatVersion'] ?? null) && $capability['textFormatVersion'] >= 1;
    }
}
class_alias(CategoryPathTestTransport::class, 'SmartCloud\\WPSuite\\AiKit\\KnowledgeBase\\KnowledgeSyncTransport');
final class CategoryPathTestRenderer { public function render(WP_Post $post): string { return 'Body'; } }
class_alias(CategoryPathTestRenderer::class, 'SmartCloud\\WPSuite\\AiKit\\KnowledgeBase\\EffectiveContentRenderer');
final class CategoryPathTestConverter { public function htmlToMarkdown(string $html): string { return $html; } }
class_alias(CategoryPathTestConverter::class, 'SmartCloud\\WPSuite\\AiKit\\KnowledgeBase\\Converter');
function get_post_modified_time(string $format, bool $gmt, WP_Post $post): string { return '2026-09-29T10:00:00Z'; }
$options['smartcloud-wpsuite/site-settings'] = ['siteId' => 'site-42'];
$posts[42] = new WP_Post(42, 'post', 'publish');
$assigned_category_terms = [$taxonomy_terms['category'][2]];
$lease = (object) ['leased_operation' => 'upsert', 'leased_source_version' => '1', 'leased_correlation_id' => 'test-paths', 'blog_id' => 1, 'post_type' => 'post', 'post_id' => 42];
unset($GLOBALS['release_gate_provider_state']);
$builder = new \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncProjectionBuilder();
$protected = clone $posts[42];
$protected->post_password = 'fixture-password';
expect(!\SmartCloud\WPSuite\AiKit\KnowledgeBase\knowledge_sync_post_is_public($protected), 'Password-protected published sources must not be public sync sources.');
$before_queries = $wpdb->queryCount;
$capture->onAfterInsertPost(42, $protected, true, $posts[42]);
expect($wpdb->queryCount === $before_queries + 1 && end($wpdb->preparedArguments)[5] === 'delete', 'Adding a source password must revoke a previously published source.');
$posts[42] = $protected;
try {
    $builder->build($lease);
    throw new RuntimeException('A protected upsert must fail closed before rendering or metadata reads.');
} catch (\SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncProjectionException $error) {
    expect($error->getMessage() === 'Leased upsert source is no longer public; its newer desired state must be processed.', 'A protected source must reject with the public-source diagnostic.');
}
$before_queries = $wpdb->queryCount;
$capture->onSetObjectTerms(42, [], [11], 'post_tag', false, []);
$capture->onBaseMetadataChanged(42, 'post-42/base', 'main');
expect($wpdb->queryCount === $before_queries, 'Metadata and taxonomy changes must not restore a protected source.');
$posts[42] = new WP_Post(42, 'post', 'publish');
$legacy_fingerprint = $baseline_class::serializerFingerprint();
$legacy = $builder->build($lease);
expect(!isset($legacy['document']['classification']['categoryPaths']), 'Capability absence must preserve the legacy projection payload.');
CategoryPathTestTransport::$enabled = true;
$path_fingerprint = $baseline_class::serializerFingerprint();
expect($path_fingerprint !== $legacy_fingerprint, 'Capability upgrade must invalidate content baselines.');
$modern = $builder->build($lease);
expect($modern['document']['classification']['categoryPaths'] === ['Clinicians', 'Clinicians/Specialists', 'Clinicians/Specialists/Digestive'], 'Capability-aware projection must include complete category prefixes.');
expect($modern['document']['classification']['category'] === 'Clinicians' && $modern['document']['classification']['subcategory'] === 'Specialists', 'Modern projection must retain compatible scalar fields.');
$GLOBALS['test_override_metadata'] = [];
$options['smartcloud_ai_kit_kb_base_url_override'] = 'https://www.example.com/root';
$released_url = 'https://dev.example.com/blog/previous-public-path/?ref=kb#details';
$gated_lease = (object) array_replace((array) $lease, [
    'publisher_gate_required' => 1,
    'last_public_url' => $released_url,
]);
$gated = $builder->build($gated_lease);
expect($gated['document']['canonicalUrl'] === 'https://www.example.com/root/blog/previous-public-path/?ref=kb#details', 'Gated source links must use the released path with the configured public base URL.');
$GLOBALS['test_override_metadata'] = ['postUrl' => 'https://authored.example.com/case-study/'];
$gated_explicit = $builder->build($gated_lease);
expect($gated_explicit['document']['canonicalUrl'] === 'https://authored.example.com/case-study/', 'An explicit source URL must take precedence over a gated permalink.');
$GLOBALS['test_override_metadata'] = [];
unset($options['smartcloud_ai_kit_kb_base_url_override']);
expect($builder->build($gated_lease)['document']['canonicalUrl'] === $released_url, 'Without a base override, a gated source must retain its released URL.');
$deleted = $builder->build((object) array_replace((array) $gated_lease, ['leased_operation' => 'delete']));
expect($deleted['lastPublicUrl'] === $released_url, 'Deletion must retain the original release-gate URL snapshot.');
unset($GLOBALS['test_override_metadata']);
CategoryPathTestTransport::$enabled = false;
expect($baseline_class::serializerFingerprint() === $legacy_fingerprint, 'Capability rollback must restore the legacy fingerprint and trigger reconciliation.');
echo "Category path projection and reconciliation tests passed.\n";
CategoryPathTestTransport::$enabled = true;
$taxonomy_terms['category'][0]->name = 'Invalid/Root';
$expect_path_error('category_path_invalid', static fn() => (new KnowledgeSyncVocabularyService())->desiredNamespaces());
$taxonomy_terms['category'][0]->name = 'Clinicians';
$taxonomy_terms['category'][0]->parent = 12;
$expect_path_error('taxonomy_parent_invalid', static fn() => (new KnowledgeSyncVocabularyService())->desiredNamespaces());
$taxonomy_terms['category'][0]->parent = 0;

final class TestKnowledgeSyncTransportException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct($errorCode);
    }
}
class_alias(TestKnowledgeSyncTransportException::class, 'SmartCloud\\WPSuite\\AiKit\\KnowledgeBase\\KnowledgeSyncTransportException');
$GLOBALS['test_dispatch_error'] = new TestKnowledgeSyncTransportException('taxonomy_paths_required');
$GLOBALS['test_db_columns'] = [1];
$GLOBALS['test_db_value'] = 1;
$GLOBALS['test_db_results'] = [(object) array_merge((array) $lease, [
    'id' => 1, 'consumer_id' => 'wordpress-blog-1',
    'desired_generation' => 1, 'leased_generation' => 1,
])];
$GLOBALS['test_db_row'] = (object) ['desired_generation' => 1, 'leased_generation' => 1, 'attempt_count' => 0];
$dispatch = new \ReflectionMethod($runtime, 'dispatchOutbox');
$retry_result = $dispatch->invoke($runtime, 10);
expect(($retry_result['status'] ?? '') === 'transport-retry', 'A taxonomy readiness rejection must remain retryable.');
expect(($retry_result['errorCode'] ?? '') === 'taxonomy_paths_required', 'Transport retry diagnostics must retain the exact backend rejection code.');
$retry_args = end($wpdb->preparedArguments);
expect(in_array('retry_wait', $retry_args, true), 'The failed delivery must enter retry_wait, not a permanent blocked state.');
expect(in_array('taxonomy_paths_required', $retry_args, true), 'The durable outbox must retain the backend readiness diagnostic.');
unset($GLOBALS['test_dispatch_error'], $GLOBALS['test_db_columns'], $GLOBALS['test_db_value'], $GLOBALS['test_db_results'], $GLOBALS['test_db_row']);
echo "Knowledge-sync readiness retry diagnostic tests passed.\n";

// Reconcile real published rows with warnings promoted to failures: the disabled
// gate must not read an uninitialized optional cursor or change review policy.
$settings->save(['publicReleaseGate' => 'disabled']);
$policies->saveForPostType('post', ['enabled' => true, 'reviewPolicy' => 'wordpress-publish-is-approval']);
$GLOBALS['test_db_columns'] = [42];
$GLOBALS['test_db_row'] = (object) [
    'id' => 1, 'status' => 'building', 'cursor_post_id' => 0, 'high_water_post_id' => 42,
];
$baseline_service = new $baseline_class(
    $policies, $outbox, new \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncBaselineRepository()
);
set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
    throw new \ErrorException($message, 0, $severity, $file, $line);
});
try {
    $before_arguments = count($wpdb->preparedArguments);
    $ungated = $baseline_service->reconcilePage('post', 10);
    expect($ungated['status'] === 'ready' && $ungated['processed'] === 1, 'Ungated reconciliation must scan a published source without warnings.');
    $enqueue_arguments = array_values(array_filter(
        array_slice($wpdb->preparedArguments, $before_arguments),
        static fn(array $args): bool => ($args[5] ?? null) === 'upsert'
    ));
    expect(count($enqueue_arguments) === 1, 'Ungated reconciliation must enqueue the published source.');
    expect($enqueue_arguments[0][6] === 'pending' && $enqueue_arguments[0][10] === 0, 'Ungated sources must remain pending without publisher eligibility requirements.');

    $policies->saveForPostType('post', ['enabled' => true, 'reviewPolicy' => 'manual-kb-review']);
    $before_arguments = count($wpdb->preparedArguments);
    $baseline_service->reconcilePage('post', 10);
    $manual_arguments = array_values(array_filter(
        array_slice($wpdb->preparedArguments, $before_arguments),
        static fn(array $args): bool => ($args[5] ?? null) === 'upsert'
    ));
    expect($manual_arguments[0][6] === 'blocked' && $manual_arguments[0][9] === 'manual_review_required', 'Disabling the publisher gate must not bypass manual Knowledge Base review.');

    $settings->save(['publicReleaseGate' => 'static-publisher']);
    $GLOBALS['test_db_row_resolver'] = static function (string $query, array $args): ?object {
        unset($query);
        return str_contains((string) ($args[0] ?? ''), 'release_cursors') ? null : $GLOBALS['test_db_row'];
    };
    $waiting = $baseline_service->reconcilePage('post', 10);
    expect($waiting['status'] === 'waiting-public-release' && $waiting['processed'] === 0, 'The enabled gate must still fail closed without a verified publisher cursor.');

    $policies->saveForPostType('post', ['enabled' => true, 'reviewPolicy' => 'wordpress-publish-is-approval']);
    $GLOBALS['test_db_row_resolver'] = static function (string $query, array $args) use ($release_cursor): ?object {
        unset($query);
        return str_contains((string) ($args[0] ?? ''), 'release_cursors') ? $release_cursor : $GLOBALS['test_db_row'];
    };
    $GLOBALS['release_gate_provider_state'] = [
        'contractVersion' => 1, 'provider' => 'smartcloud-static-publisher', 'available' => true,
        'configuredConsumerIds' => ['content-sync:production'], 'lastPostEventSequence' => 70,
        'verifiedReleases' => [[
            'consumerId' => 'content-sync:production', 'rootBlogId' => 1, 'includeSubsites' => false,
            'scopeFingerprint' => str_repeat('a', 64), 'baselineId' => str_repeat('b', 64),
            'committedSequence' => 70, 'postTypes' => ['post'],
        ]],
    ];
    $before_arguments = count($wpdb->preparedArguments);
    $covered = $baseline_service->reconcilePage('post', 10);
    $covered_arguments = array_values(array_filter(
        array_slice($wpdb->preparedArguments, $before_arguments),
        static fn(array $args): bool => ($args[5] ?? null) === 'upsert'
    ));
    expect($covered['status'] === 'ready' && count($covered_arguments) === 1, 'The enabled gate must still reconcile a source covered by a verified release.');
    expect($covered_arguments[0][10] === 1 && $covered_arguments[0][11] === 'content-sync:production' && $covered_arguments[0][12] === '70', 'Gated work must retain the exact verified publisher consumer and sequence.');

    $GLOBALS['release_gate_provider_state']['lastPostEventSequence'] = 71;
    $before_arguments = count($wpdb->preparedArguments);
    $baseline_service->reconcilePage('post', 10);
    $uncovered_arguments = array_filter(
        array_slice($wpdb->preparedArguments, $before_arguments),
        static fn(array $args): bool => ($args[5] ?? null) === 'upsert'
    );
    expect($uncovered_arguments === [], 'A source newer than the verified release must not be enqueued.');
} finally {
    restore_error_handler();
    unset($GLOBALS['test_db_row_resolver'], $GLOBALS['test_db_columns'], $GLOBALS['test_db_row']);
}
echo "Knowledge-sync optional publisher cursor reconciliation tests passed.\n";

// Missing automation transport must be visible to callers, not a silent successful pass.
unset($GLOBALS['release_gate_provider_state'], $GLOBALS['test_dispatch_error']);
$dispatch = new \ReflectionMethod($runtime, 'dispatchOutbox');
$unavailable = $dispatch->invoke($runtime, 10);
expect(($unavailable['status'] ?? '') === 'transport-unavailable' && ($unavailable['processed'] ?? -1) === 0, 'Unavailable automation transport must produce an explicit zero-delivery outcome.');
echo "Knowledge-sync unavailable transport diagnostic test passed.\n";

final class CommerceArticleTestProvider
{
    public static array $articles = [];
    public static function knowledgeArticles(): array { return self::$articles; }
}
class_alias(CommerceArticleTestProvider::class, 'SmartCloud\\WPSuite\\Commerce\\WordPressProtection');
$posts[420] = new WP_Post(420, 'page', 'private');
$policies->saveForPostType('page', ['enabled' => true, 'reviewPolicy' => 'manual-kb-review']);
CommerceArticleTestProvider::$articles[420] = [
    'url' => 'https://example.com/paid/article/',
    'group' => 'commerce-paid',
];
$article_lease = (object) [
    'leased_operation' => 'upsert', 'leased_source_version' => '1',
    'leased_correlation_id' => 'article-test', 'blog_id' => 1, 'post_type' => 'page', 'post_id' => 420,
];
try {
    $builder->build($article_lease);
    throw new RuntimeException('Private bodies must never be projected for a legacy backend.');
} catch (\SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncProjectionException $error) {
    expect($error->error_code === 'commerce_private_articles_unavailable', 'A private projection requires explicit backend capability.');
}
CategoryPathTestTransport::$privateArticles = true;
$article_projection = $builder->build($article_lease);
expect($article_projection['schemaVersion'] === 4, 'Private upserts require the protected wire envelope.');
expect($article_projection['document']['canonicalUrl'] === 'https://example.com/paid/article/', 'Citations must use the protected route.');
expect($article_projection['document']['protectedArticleGroup'] === 'commerce-paid', 'The WordPress rule determines the required group.');
expect(!isset($article_projection['document']['structuredContent']), 'Private content must not be exposed through structured records.');
$capture->onCommerceArticleRulesChanged([420]);
$article_args = end($wpdb->preparedArguments);
expect($article_args[5] === 'upsert' && $article_args[6] === 'blocked' && $article_args[10] === 0, 'Private sources retain review and do not require a public release.');
CommerceArticleTestProvider::$articles = [];
$capture->onCommerceArticleRulesChanged([420]);
expect(end($wpdb->preparedArguments)[5] === 'delete', 'Removing the protected article rule must queue deletion.');
echo "Commerce private article capture and projection tests passed.\n";

$config = new KnowledgeSyncSettingsStore();
$firstRevision = \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncConfiguration::revision(KnowledgeSyncSettingsStore::OPTION_NAME);
$before = $config->get();
$patched = $config->save(['syncIntervalMinutes' => 25], $firstRevision);
expect($patched['revision'] !== $firstRevision && $patched['settings'] === array_replace($before, ['syncIntervalMinutes' => 25]), 'A scoped update preserves enrollment and unrelated settings.');
try {
    $config->save(['syncIntervalMinutes' => 60], $firstRevision);
    throw new RuntimeException('Stale configuration accepted.');
} catch (\SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncConfigurationConflict) {
    expect($config->get()['syncIntervalMinutes'] === 25, 'Stale writes preserve the current interval.');
}
$GLOBALS['test_configuration_lock_busy'] = true;
try {
    $config->save($before);
    throw new RuntimeException('Native admin update bypassed the configuration lock.');
} catch (\SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncConfigurationConflict) {
    expect($config->get()['syncIntervalMinutes'] === 25, 'Native writes share the lock with MCP.');
} finally {
    unset($GLOBALS['test_configuration_lock_busy']);
}
echo "Knowledge-sync revision and native locking tests passed.\n";

$settings->save(['publicReleaseGate' => 'disabled']);
$policies->saveForPostType('post', ['enabled' => true, 'reviewPolicy' => 'wordpress-publish-is-approval']);
$policies->saveForPostType('page', ['enabled' => true, 'reviewPolicy' => 'manual-kb-review']);
$posts[901] = new WP_Post(901, 'post', 'publish');
$posts[902] = new WP_Post(902, 'post', 'draft');
$posts[903] = new WP_Post(903, 'page', 'publish');
$GLOBALS['test_db_results'] = [
    (object) ['id' => 91, 'post_type' => 'post', 'post_id' => 901, 'source_sequence' => 3, 'desired_generation' => 4],
    (object) ['id' => 92, 'post_type' => 'post', 'post_id' => 902, 'source_sequence' => 3, 'desired_generation' => 4],
    (object) ['id' => 93, 'post_type' => 'page', 'post_id' => 903, 'source_sequence' => 3, 'desired_generation' => 4],
];
CategoryPathTestTransport::$recoveryPages = [
    '' => [
        'status' => 'available',
        'sources' => [['sourceKey' => '2#post#901', 'sourceVersion' => 99]],
        'nextPageToken' => 'following-page',
    ],
    'following-page' => [
        'status' => 'available',
        'sources' => [
            ['sourceKey' => '1#post#901', 'sourceVersion' => 21],
            ['sourceKey' => '1#post#902', 'sourceVersion' => 21],
            ['sourceKey' => '1#page#903', 'sourceVersion' => 21],
        ],
    ],
];
$recover = new \ReflectionMethod($runtime, 'recoverStaleVersions');
$vocabulary_result = ['status' => 'unchanged'];
$args = [$policies, new KnowledgeSyncVocabularyService(), &$vocabulary_result];
$queries = $wpdb->queryCount;
expect($recover->invokeArgs($runtime, $args)['reopened'] === 0, 'Another blog cannot advance this source version.');
expect($recover->invokeArgs($runtime, $args)['reopened'] === 1, 'Only the published automatic source is eligible.');
expect($wpdb->queryCount === $queries + 1, 'Recovery must not change drafts or manually reviewed content.');
$rebase_args = end($wpdb->preparedArguments);
$rebase_sql = end($wpdb->preparedQueries);
expect(array_slice($rebase_args, 1, 2) === [22, '22'] && array_slice($rebase_args, 4) === [91, 1, 4, 3], 'Recovery advances the source version above the signed floor and compares the original generation.');
expect(str_contains($rebase_sql, "desired_operation = 'upsert'") && str_contains($rebase_sql, 'publisher_gate_required = 0'), 'Deletes and release-gated rows must stay outside recovery.');
unset($GLOBALS['test_db_results'], $posts[901], $posts[902], $posts[903]);
echo "Knowledge-sync source version recovery tests passed.\n";
