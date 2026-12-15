<?php
/*
Plugin Name: Simple XML Sitemap Generator
Plugin URI: http://www.chefblogger.me
Description: XML Sitemap creates an XML for use with Google and Yahoo (and Yes! Bing too). Just install it to your wordpress installation and let the plugin do his job. <a href="options-general.php?page=QWA_sxmlsg">Administration</a>
Version: 2.6
Author: Eric-Oliver Mächler
Author URI: http://www.chefblogger.me
Requires at least: 4.0
Tested up to: 7.2
Text Domain: simple-xml-sitemap-generator
Domain Path: /languages
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html
*/

include 'conf.php';

// Funktion zum Einbinden des PHP-Stylesheets
function sxmlsg_enqueue_styles()
{
  // Pfad zum PHP-Stylesheet
  $php_file = plugins_url('css/style.php', __FILE__);
  wp_enqueue_style('sxmlsg-style', $php_file, array(), '2.6');
}

add_action('admin_enqueue_scripts', 'sxmlsg_enqueue_styles');
//add_action('wp_enqueue_scripts', 'sxmlsg_enqueue_styles');


// Mehrsprachigkeit laden
function my_plugin_initsimplexmlsitemapgenerator()
{
  load_plugin_textdomain('simple-xml-sitemap-generator', false, dirname(plugin_basename(__FILE__)) . '/languages');
}
add_action('init', 'my_plugin_initsimplexmlsitemapgenerator');

// WordPress internen XML Sitemap Generator abschalten
add_filter('wp_sitemaps_enabled', '__return_false');

// Formular und XML verwenden dieselben öffentlich aufrufbaren Beitragstypen.
function sxmlsg_post_types()
{
  $types = array('automatic' => array(), 'optional' => array());
  foreach (get_post_types(array('public' => true), 'objects') as $slug => $type) {
    if ($type->_builtin && !in_array($slug, array('post', 'page'), true)) continue;
    if (!$type->_builtin && !$type->publicly_queryable) continue;
    if (function_exists('is_post_type_viewable') && !is_post_type_viewable($type)) continue;

    $group = in_array($slug, array('post', 'page', 'product'), true) ? 'automatic' : 'optional';
    $types[$group][$slug] = $type->labels->name;
  }
  return $types;
}

function sxmlsg_cpt_slugs($value)
{
  $slugs = array_map('trim', explode(',', strtolower((string) $value)));
  return array_unique(array_diff($slugs, array('')));
}

function sxmlsg_included_post_types()
{
  $types = sxmlsg_post_types();
  $selected = sxmlsg_cpt_slugs(get_option('sxmlsg_cpt', ''));
  return array_merge(array_keys($types['automatic']), array_intersect($selected, array_keys($types['optional'])));
}

// Sitemap-Erstellung
function sg_create_sitemap()
{
  $post_types = sxmlsg_included_post_types();
  if (!$post_types) return;

  $postsForSitemap = get_posts(array(
    'numberposts' => -1,
    'orderby'     => 'modified',
    'post_type'   => $post_types,
    'post_status' => 'publish',
    'has_password' => false,
    'order'       => 'DESC'
  ));

  $sitemap = '<?xml version="1.0" encoding="UTF-8"?>';
  $sitemap .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';

  foreach ($postsForSitemap as $post) {
    setup_postdata($post);
    $postdate = explode(" ", $post->post_modified);

    $xml_textid = $post->ID;
    $xml_custom_field = get_post_meta($xml_textid, 'sitemap', true);
    $xml_sitemapscore = get_post_meta($xml_textid, 'sitemapscore', true);

    $include_post = ($xml_custom_field !== 'no');
    $score_valid = is_numeric($xml_sitemapscore);

    if ($include_post) {
      $priority = $score_valid ? esc_html($xml_sitemapscore) : '0.8';

      $sitemap .= '<url>' .
        '<loc>' . esc_url(get_permalink($post->ID)) . '</loc>' .
        '<lastmod>' . esc_html($postdate[0]) . '</lastmod>' .
        '<changefreq>daily</changefreq>' .
        '<priority>' . $priority . '</priority>' .
        '</url>';
    }
  }

  // Kategorien hinzufügen
  if (get_option('sxmlsg_kategorien') === 'Ja') {
    $categories = get_categories(array(
      'orderby' => 'name',
      'order'   => 'ASC'
    ));

    $sxmlsg_kategorien_datum = gmdate("Y-m-d");

    foreach ($categories as $category) {
      $sitemap .= '<url>' .
        '<loc>' . esc_url(get_category_link($category->term_id)) . '</loc>' .
        '<lastmod>' . esc_html($sxmlsg_kategorien_datum) . '</lastmod>' .
        '<changefreq>daily</changefreq>' .
        '<priority>0.8</priority>' .
        '</url>';
    }
  }

  $sitemap .= '</urlset>';

  // WP_Filesystem verwenden
  global $wp_filesystem;

  if (empty($wp_filesystem)) {
    require_once ABSPATH . 'wp-admin/includes/file.php';
    if (!WP_Filesystem()) return;
  }

  if ($wp_filesystem) {
    $sitemap_file = ABSPATH . 'sitemap.xml';

    // Sicherstellen, dass das Stammverzeichnis beschreibbar ist
    if (is_link($sitemap_file)) return;
    if ($wp_filesystem->is_writable(ABSPATH)) {
      if ($wp_filesystem->put_contents($sitemap_file, $sitemap, FS_CHMOD_FILE)) {
        update_option('sxmlsg_sitemap_hash', hash('sha256', $sitemap));
      }
    } else {
      error_log('Sitemap-Verzeichnis ist nicht beschreibbar: ' . ABSPATH);
    }
  } else {
    error_log('WP_Filesystem konnte nicht initialisiert werden.');
  }
}

add_action("publish_post", "sg_create_sitemap");
add_action("publish_page", "sg_create_sitemap");

function sxmlsg_post_visibility_changed($post_id, $after, $before)
{
  if ($before->post_status !== 'publish') return;
  if ($after->post_status === 'publish') {
    if ($before->post_password === $after->post_password) return;
    // Beiträge und Seiten wurden bereits über die publish-Hooks aktualisiert.
    if (in_array($after->post_type, array('post', 'page'), true)) return;
  }
  if (in_array($before->post_type, sxmlsg_included_post_types(), true)) sg_create_sitemap();
}
add_action('post_updated', 'sxmlsg_post_visibility_changed', 10, 3);
