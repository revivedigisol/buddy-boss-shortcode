<?php
// Helper: LearnDash group ID → BuddyBoss group ID

function bb_get_group_id_by_ld_group($ld_group_id)
{
    global $wpdb, $bp;

    if (! bp_is_root_blog()) {
        switch_to_blog(bp_get_root_blog_id());
    }

    $bb_id = $wpdb->get_var(
        $wpdb->prepare(
            "
            SELECT group_id
            FROM {$bp->table_prefix}bp_groups_groupmeta
            WHERE meta_key = '_sync_group_id'
              AND meta_value = %d
            LIMIT 1
            ",
            (int) $ld_group_id
        )
    );

    restore_current_blog();

    return $bb_id ? (int) $bb_id : 0;
}

// Helper: Get BuddyPress group IDs by group type slug
function bb_get_group_ids_by_group_type($group_type = '', $taxonomy = 'bp_group_type')
{
    global $wpdb, $bp;

    if (!$group_type) return [];

    $term = get_term_by('slug', $group_type, $taxonomy);
    if (!$term) return [];

    $taxonomy_id = (int) $term->term_taxonomy_id;
    $groups_table = $bp->table_prefix . 'bp_groups';
    $term_relationships = $wpdb->term_relationships;

    $query = "
        SELECT g.id
        FROM $groups_table g
        WHERE g.id IN (
            SELECT object_id
            FROM $term_relationships
            WHERE term_taxonomy_id = %d
        )
    ";

    // Return as integers
    return array_map('intval', $wpdb->get_col($wpdb->prepare($query, $taxonomy_id)));
}
function bb_get_product_id_by_ld_group($ld_group_id)
{
    global $wpdb;

    // Serialized integer pattern: i:9540;
    $serialized_fragment = sprintf('i:%d;', (int) $ld_group_id);

    $product_id = $wpdb->get_var(
        $wpdb->prepare(
            "
            SELECT post_id
            FROM {$wpdb->postmeta}
            WHERE meta_key = '_related_group'
              AND meta_value LIKE %s
            LIMIT 1
            ",
            '%' . $wpdb->esc_like($serialized_fragment) . '%'
        )
    );

    return $product_id ? (int) $product_id : 0;
}

function bb_get_group_priority($group_title)
{
    $normalized_title = strtolower((string) $group_title);

    $priority_map = [
        'digital literacy' => 0,
        'web navigators'   => 1,
        'remote efficiency' => 2,
        'impact productivity' => 3,
    ];

    foreach ($priority_map as $keyword => $priority) {
        if (strpos($normalized_title, $keyword) !== false) {
            return $priority;
        }
    }

    return 999;
}

// Shortcode: Render groups filtered by group_type or all if none
function render_groups_hub_shortcode($atts)
{
    $atts = shortcode_atts(
        ['group_type' => ''], // comma-separated slugs
        $atts
    );

    $filter_types = [];
    if (strlen(trim($atts['group_type']))) {
        $filter_types = array_map('trim', explode(',', $atts['group_type']));
    }

    // If filter types are provided, get BuddyBoss group IDs for them
    $buddyboss_group_ids = [];
    if (!empty($filter_types)) {
        foreach ($filter_types as $type_slug) {
            $buddyboss_group_ids = array_merge($buddyboss_group_ids, bb_get_group_ids_by_group_type($type_slug));
        }
        $buddyboss_group_ids = array_unique(array_map('intval', $buddyboss_group_ids));
    }

    // Get all LearnDash groups
    $learn_dash_groups = get_posts([
        'post_type'      => 'groups',
        'posts_per_page' => -1,
        'post_status'    => 'publish',
    ]);

    if (empty($learn_dash_groups)) {
        return '<p>No groups found.</p>';
    }

    usort($learn_dash_groups, function ($a, $b) {
        $priority_a = bb_get_group_priority($a->post_title);
        $priority_b = bb_get_group_priority($b->post_title);

        if ($priority_a === $priority_b) {
            return strcmp($a->post_title, $b->post_title);
        }

        return $priority_a <=> $priority_b;
    });

    ob_start();
?>

    <div class="container">
        <h1><?php echo esc_html(!empty($filter_types) ? ucwords(implode(', ', $filter_types)) : 'Groups'); ?></h1>
        <p>Browse available groups.</p>

        <div class="groups-hub-controls">
            <span class="gh-label">View:</span>
            <button class="groups-view-toggle" data-view="list" aria-pressed="false" title="List view">
                <span class="icon-list"></span>
            </button>
            <button class="groups-view-toggle" data-view="grid" aria-pressed="true" title="Grid view">
                <span class="icon-grid">
                    <i></i><i></i><i></i><i></i>
                </span>
            </button>
        </div>

        <div class="groups-hub view-grid" id="groups-hub-root">
            <div class="groups-items">
                <?php foreach ($learn_dash_groups as $ld_group) :


                    $ld_group_id = $ld_group->ID;

                    $bb_group_id = bb_get_group_id_by_ld_group($ld_group_id);

                    // If filter types exist, skip groups not in filtered BuddyBoss IDs
                    if (!empty($buddyboss_group_ids) && (!$bb_group_id || !in_array($bb_group_id, $buddyboss_group_ids, true))) {
                        continue;
                    }

                    // BuddyBoss group object
                    $group_obj = $bb_group_id ? groups_get_group($bb_group_id) : null;
                    $group_name = $group_obj->name ?? $ld_group->post_title;
                    $group_url  = $group_obj ? bp_get_group_permalink($group_obj) : get_permalink($ld_group_id);

                    // LearnDash pricing
                    $price_type = get_post_meta($ld_group_id, '_ld_price_type', true);

                    $is_paid_group    = in_array($price_type, ['paynow', 'subscribe', 'closed'], true);

                    $product_id = bb_get_product_id_by_ld_group($ld_group_id);

                    $product_name = $product_price = $product_url = '';
                    if ($product_id && function_exists('wc_get_product')) {
                        $product = wc_get_product($product_id);
                        if ($product) {
                            $product_name  = $product->get_name();
                            $product_price = function_exists('wc_price') ? wc_price($product->get_price()) : $product->get_price();
                            $product_url   = get_permalink($product_id);
                        }
                    }
                    // Access checks
                    $current_user = wp_get_current_user();
                    $user_id = $current_user->ID;
                    $logged_in  = is_user_logged_in();
                    $has_access = $logged_in && learndash_is_user_in_group($user_id, $ld_group_id);
                    $has_bought = $has_access;
                ?>
                    <?php
                    // --- GROUP AVATAR ---
                    $avatar_url = '';

                    if (function_exists('bp_core_fetch_avatar')) {
                        $avatar_url = bp_core_fetch_avatar([
                            'item_id' => (int) $bb_group_id,
                            'object'  => 'group',
                            'type'    => 'full',
                            'width'   => 120,
                            'height'  => 120,
                            'html'    => false, // return URL
                        ]);
                    }

                    if (empty($avatar_url)) {
                        $avatar_url = get_stylesheet_directory_uri() . '/images/group-placeholder.png';
                    }

                    // --- GROUP COVER ---
                    $cover_url = '';

                    if (function_exists('bp_attachments_get_attachment')) {
                        $cover_url = bp_attachments_get_attachment('url', [
                            'object_dir' => 'groups',
                            'item_id'    => (int) $bb_group_id,
                        ]);
                    }

                    if (empty($cover_url)) {
                        $cover_url = get_stylesheet_directory_uri() . '/images/group-cover-placeholder.jpg';
                    }

                    // --- GROUP EXCERPT ---
                    if (! empty($ld_group->post_excerpt)) {
                        $excerpt = $ld_group->post_excerpt;
                    } else {
                        $excerpt = wp_trim_words(
                            wp_strip_all_tags(strip_shortcodes($ld_group->post_content)),
                            18,
                            '…'
                        );
                    }
                    ?>


                    <article class="group-item">
                        <div class="group-card-header" style="<?php echo esc_attr($cover_url ? 'background-image: url(' . $cover_url . ');' : ''); ?>">
                            <div class="header-accent"></div>
                            <h3 class="group-title"><?php echo esc_html($group_name); ?></h3>
                        </div>
                        <div class="group-card-body">
                            <div class="group-avatar-wrap">
                                <img class="group-avatar" src="<?php echo esc_url($avatar_url); ?>" alt="<?php echo esc_attr($group_name); ?>" />
                            </div>
                            <div class="group-body-content">
                                <a class="group-link" href="<?php echo esc_url($group_url); ?>"><?php echo esc_html($group_name); ?></a>
                                <?php if ($product_name) : ?>
                                    <div class="group-product">
                                        <a href="<?php echo esc_url($product_url); ?>"><?php echo esc_html($product_name);  ?></a>
                                        <?php if ($product_price) : ?>
                                            <span class="product-price">(<?php echo $product_price; ?>)</span>
                                        <?php endif; ?>
                                    </div>
                                <?php elseif ($price_type) : ?>
                                    <div class="group-product">
                                        <span style="color: #2b8ad6;"><?php echo esc_html(ucfirst($price_type)); ?></span>
                                    </div>
                                <?php endif; ?>
                                <div class="group-excerpt"><?php echo wp_kses_post($excerpt); ?></div>
                                <div class="group-actions">
                                    <?php if ($is_paid_group && $product_id && ! $has_bought) : ?>
                                        <a class="btn btn-cta" href="<?php echo esc_url($product_url); ?>">Get started</a>
                                    <?php else: ?>
                                        <a class="btn btn-primary" href="<?php echo esc_url($group_url); ?>">View group</a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </div>

        <style>
            /* Container */
            .container {
                max-width: 1180px;
                margin: 0 auto;
                padding: 20px 18px;
            }

            .groups-hub-controls {
                margin: 12px 0 20px;
                display: flex;
                justify-content: flex-end;
                gap: 8px;
                align-items: center;
            }

            .gh-label {
                color: #6b7280;
                margin-right: 8px;
                font-size: 14px;
            }

            .groups-view-toggle {
                width: 36px;
                height: 36px;
                border: 1px solid #ddd;
                background: #fff;
                border-radius: 6px;
                cursor: pointer;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                padding: 4px
            }

            .groups-view-toggle[aria-pressed="true"] {
                border-color: #2b8ad6;
                box-shadow: 0 1px 0 rgba(0, 0, 0, 0.04);
            }

            .groups-view-toggle .icon-list {
                display: block;
                width: 16px;
                height: 16px;
                border: 1px solid #c7c7c7;
                background: #fff;
                border-radius: 2px
            }

            .groups-view-toggle .icon-grid {
                display: grid;
                grid-template-columns: repeat(2, 8px);
                grid-gap: 4px
            }

            .groups-view-toggle .icon-grid i {
                width: 8px;
                height: 8px;
                background: #c7c7c7;
                display: block;
                border-radius: 1px
            }

            /* Grid layout */
            .groups-items {
                display: grid;
                grid-template-columns: repeat(4, 1fr);
                gap: 20px;
                align-items: start;
                /* ensure cards align to top, avoid staggered headers */
            }

            @media (max-width:1100px) {
                .groups-items {
                    grid-template-columns: repeat(3, 1fr);
                }
            }

            @media (max-width:800px) {
                .groups-items {
                    grid-template-columns: repeat(2, 1fr);
                }
            }

            @media (max-width:480px) {
                .groups-items {
                    grid-template-columns: repeat(1, 1fr);
                }
            }

            .group-item {
                background: #fff;
                border: 1px solid #e6e6e6;
                border-radius: 8px;
                overflow: hidden;
                display: flex;
                flex-direction: column;
            }


            .group-card-header {
                background: #000;
                color: #fff;
                padding: 0;
                text-align: center;
                position: relative;
                display: flex;
                align-items: center;
                justify-content: center;
                height: 64px;
                border-top-left-radius: 8px;
                border-top-right-radius: 8px;
                background-position: center;
                background-size: cover;
            }

            /* decorative short white lines above and below the title */
            .group-card-header::before,
            .group-card-header::after {
                content: '';
                position: absolute;
                height: 4px;
                width: 110px;
                /* fixed length to avoid stretching */
                background: #fff;
                left: 50%;
                transform: translateX(-50%);
                border-radius: 2px;
            }

            .group-card-header::before {
                top: 12px
            }

            .group-card-header::after {
                bottom: 12px
            }

            .group-card-header .header-accent {
                display: none
            }

            .group-title {
                margin: 0;
                font-size: 18px;
                font-weight: 700;
                color: #fff;
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
                padding: 0 12px;
                width: 100%;
                box-sizing: border-box;
            }

            .group-card-body {
                display: flex;
                gap: 12px;
                padding: 14px;
                align-items: flex-start;
                min-height: 200px;
                position: relative;
            }

            .groups-hub.view-grid .group-avatar-wrap {

                transform: translateY(-53px);
            }

            .group-avatar-wrap {
                flex: 0 0 84px
            }

            .group-avatar {
                width: 84px;
                height: 84px;
                object-fit: cover;
                border-radius: 6px;
                border: 1px solid #eee;
                display: block;
                margin-top: -42px;
            }

            /* Grid: position avatar as a small square overlapping the top border */
            .groups-hub.view-grid .group-item {
                position: relative
            }

            .groups-hub.view-grid .group-avatar-wrap {
                position: absolute;
                left: 14px;
                top: 44px;
                width: 64px;
                height: 64px
            }

            .groups-hub.view-grid .group-avatar {
                width: 64px;
                height: 64px;
                border-radius: 6px;
                margin-top: 0;
                box-shadow: 0 1px 0 rgba(0, 0, 0, 0.05)
            }

            .groups-hub.view-grid .group-card-body {
                padding-left: 20px;
                padding-bottom: 72px
            }

            .groups-hub.view-grid .group-body-content {
                padding-top: 50px
            }

            .groups-hub.view-grid .group-item {
                position: relative;
                padding-bottom: 18px
            }

            /* place actions bottom-right on grid cards */
            .groups-hub.view-grid .group-actions {
                position: absolute;
                right: 18px;
                bottom: 18px
            }

            .groups-hub.view-grid .group-actions .btn {
                display: inline-block
            }

            /* nudge title slightly so it's visually centered between decorative lines */
            .groups-hub.view-grid .group-card-header .group-title {
                transform: translateY(0)
            }

            .groups-hub.view-list .group-card-header {
                display: none;
            }

            /* ensure cover image is only visible in list view; grid keeps black band */
            .groups-hub.view-grid .group-card-header {
                background-image: none !important
            }

            /* Make grid cards consistent height so headers line up */
            .groups-hub.view-grid .group-item {
                min-height: 360px;
                width: 300px;
                display: flex;
                flex-direction: column
            }

            .groups-hub.view-grid .group-card-body {
                flex: 1 1 auto
            }

            .group-product a {
                color: #2b8ad6;
                text-decoration: none;
                font-weight: 600
            }

            .product-price {
                margin-left: 8px;
                color: #374151
            }

            .group-excerpt {
                color: #6b7280;
                font-size: 13px;
                margin-top: 6px
            }

            /* Hide full description on grid cards; show only in list view */
            .groups-hub.view-grid .group-excerpt {
                display: none
            }

            .groups-hub.view-list .group-excerpt {
                display: block
            }

            /* Tidy up header and avatar overlap */
            .group-card-header {
                padding: 14px 12px;
                border-bottom: none;
            }

            .group-avatar {
                margin-top: 6px
            }

            .group-link {
                display: block;
                font-size: 18px;
                font-weight: 700;
                color: #111;
                margin-bottom: 6px;
                text-decoration: none
            }

            .group-actions {
                margin-top: 10px
            }

            .btn {
                display: inline-block;
                padding: 8px 12px;
                border-radius: 6px;
                text-decoration: none
            }

            .btn-primary {
                background: #2b8ad6;
                color: #fff
            }

            .btn-primary:hover {
                color: #000;
            }

            .btn-cta {
                background: #ffb400;
                color: #000
            }

            .btn-cta:hover {
                color: #fff;
            }

            /* List view */
            .groups-hub.view-list .groups-items {
                grid-template-columns: 1fr;
            }

            /* In list view we want the header as a full-width hero on top of the card
               (not placed as a left column). Keep the article stacked vertically, then
               make the card body a horizontal row for avatar + content. */
            .groups-hub.view-list .group-item {
                flex-direction: column;
                padding: 0;
                /* header provides the hero spacing */
            }

            .groups-hub.view-list .group-card-body {
                display: flex;
                flex-direction: row;
                gap: 12px;
                padding: 14px;
                align-items: flex-start;
            }

            .groups-hub.view-list .group-avatar-wrap {
                position: relative;
                flex: 0 0 120px;
                width: 120px;
                height: auto;
            }

            .groups-hub.view-list .group-avatar {
                width: 120px;
                height: 120px;
                margin-top: 0;
                border-radius: 6px;
            }

            .groups-hub.view-list .group-avatar {
                width: 120px;
                height: 120px;
                border-radius: 6px
            }

            .groups-hub.view-list .group-body-content {
                padding-left: 12px
            }
        </style>

        <script>
            (function() {
                var root = document.getElementById('groups-hub-root');
                if (!root) return;
                var key = 'groupsHubView';
                var saved = localStorage.getItem(key) || 'grid';
                root.classList.remove('view-grid', 'view-list');
                root.classList.add('view-' + saved);

                var btns = document.querySelectorAll('.groups-view-toggle');
                btns.forEach(function(b) {
                    var view = b.getAttribute('data-view');
                    b.setAttribute('aria-pressed', view === saved ? 'true' : 'false');
                    b.addEventListener('click', function() {
                        localStorage.setItem(key, view);
                        root.classList.remove('view-grid', 'view-list');
                        root.classList.add('view-' + view);
                        btns.forEach(function(x) {
                            x.setAttribute('aria-pressed', x.getAttribute('data-view') === view ? 'true' : 'false');
                        });
                    });
                });
            })();
        </script>
    </div>
<?php
    return ob_get_clean();
}

// Register shortcode
add_shortcode('groups_hub', 'render_groups_hub_shortcode');
