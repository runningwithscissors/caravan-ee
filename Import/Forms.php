<?php

namespace BisonDigital\Caravan\Import;

/**
 * Forms in imported content. A WordPress form posts to WordPress (admin-ajax.php, a REST
 * route, wp-comments-post.php…), so it cannot submit once the site has moved: each one is
 * reported for rebuilding, and content.forms = "remove" takes them out of the content.
 */
final class Forms
{
    /** Class/id fragments → the plugin that renders such forms (checked on the form and its parents). */
    private const SIGNATURES = [
        'wpcf7'             => 'Contact Form 7',
        'gform'             => 'Gravity Forms',
        'wpforms'           => 'WPForms',
        'frm_'              => 'Formidable Forms',
        'nf-form'           => 'Ninja Forms',
        'fluentform'        => 'Fluent Forms',
        'forminator'        => 'Forminator',
        'mc4wp'             => 'Mailchimp for WordPress',
        'elementor-form'    => 'Elementor Forms',
        'hts-'              => 'Hostinger',
        'hostinger'         => 'Hostinger',
        'wp-block-search'   => 'WordPress search block',
        'search-form'       => 'WordPress search',
        'commentform'       => 'WordPress comment form',
        'comment-form'      => 'WordPress comment form',
        'post-password-form' => 'WordPress password form',
    ];

    /** Shortcodes that render a form → plugin. */
    public const SHORTCODES = [
        'hostinger_contact_form' => 'Hostinger',
        'contact-form-7'         => 'Contact Form 7',
        'gravityform'            => 'Gravity Forms',
        'gravityforms'           => 'Gravity Forms',
        'wpforms'                => 'WPForms',
        'formidable'             => 'Formidable Forms',
        'ninja_form'             => 'Ninja Forms',
        'fluentform'             => 'Fluent Forms',
        'forminator_form'        => 'Forminator',
        'mc4wp_form'             => 'Mailchimp for WordPress',
    ];

    /**
     * @param string[] $shortcodes content.shortcodes_used
     * @return array<int, array{plugin: string, action: string}>
     */
    public static function find(string $html, array $shortcodes = []): array
    {
        $fromShortcode = array_values(array_intersect_key(self::SHORTCODES, array_flip($shortcodes)));
        if (stripos($html, '<form') === false) {
            return array_map(fn ($p) => ['plugin' => $p, 'action' => '(rendered by a shortcode)'], $fromShortcode);
        }
        $out = [];
        foreach (self::load($html)->getElementsByTagName('form') as $form) {
            $plugin = null;
            for ($n = $form, $depth = 0; $n instanceof \DOMElement && $depth < 4 && $plugin === null; $n = $n->parentNode, $depth++) {
                $attrs = strtolower($n->getAttribute('class') . ' ' . $n->getAttribute('id'));
                foreach (self::SIGNATURES as $needle => $name) {
                    if ($attrs !== ' ' && str_contains($attrs, $needle)) {
                        $plugin = $name;
                        break;
                    }
                }
            }
            $out[] = [
                'plugin' => $plugin ?? ($fromShortcode[0] ?? 'unknown plugin'),
                'action' => $form->getAttribute('action') !== '' ? $form->getAttribute('action') : '(submitted by JavaScript)',
            ];
        }

        return $out;
    }

    /**
     * @return array{0: string, 1: int} content without its form elements, number removed
     */
    public static function remove(string $html): array
    {
        if (stripos($html, '<form') === false) {
            return [$html, 0];
        }
        $doc = self::load($html);
        $forms = iterator_to_array($doc->getElementsByTagName('form'), false);
        foreach ($forms as $form) {
            $form->parentNode->removeChild($form);
        }
        $root = $doc->getElementById('caravan-forms-root');
        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        return [$out, count($forms)];
    }

    private static function load(string $html): \DOMDocument
    {
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="caravan-forms-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $doc;
    }
}
