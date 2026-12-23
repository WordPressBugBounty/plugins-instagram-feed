<?php

/**
 * Notice class
 *
 * @package Notices
 */
namespace InstagramFeed\Vendor\Smashballoon\Framework\Packages\Notification\Notices;

use InstagramFeed\Vendor\Smashballoon\Framework\Packages\Notification\Notices\NoticeFields;
if (!defined('ABSPATH')) {
    exit;
    // Exit if accessed directly.
}
/**
 * Abstract Notice class.
 */
abstract class Notice
{
    /**
     * Notice type
     *
     * @var string
     */
    protected $type;
    /**
     * Notice message
     *
     * @var string
     */
    protected $message;
    /**
     * Notice title
     *
     * @var array
     */
    protected $title;
    /**
     * Notice icon
     *
     * @var string
     */
    protected $icon;
    /**
     * Notice image
     *
     * @var string
     */
    protected $image;
    /**
     * Notice class
     *
     * @var string
     */
    protected $class;
    /**
     * Notice id
     *
     * @var string
     */
    protected $id;
    /**
     * Notice wrap class
     *
     * @var string
     */
    protected $wrap_class;
    /**
     * Notice wrap id
     *
     * @var string
     */
    protected $wrap_id;
    /**
     * Notice data
     *
     * @var string
     */
    protected $data;
    /**
     * Notice dismissible
     *
     * @var boolean
     */
    protected $dismissible;
    /**
     * Notice dismiss
     *
     * @var string
     */
    protected $dismiss;
    /**
     * Notice navigation
     *
     * @var boolean
     */
    protected $nav;
    /**
     * Notice nav navigation
     *
     * @var string
     */
    protected $navigation;
    /**
     * Notice buttons
     *
     * @var array
     */
    protected $buttons;
    /**
     * Notice buttons wrap start
     *
     * @var string
     */
    protected $buttons_wrap_start;
    /**
     * Notice buttons wrap end
     *
     * @var string
     */
    protected $buttons_wrap_end;
    /**
     * Notice wrap schema
     *
     * @var string
     */
    protected $wrap_schema;
    /**
     * Notice styles
     *
     * @var string
     */
    protected $styles;
    /**
     * Notice fields
     *
     * @var array
     */
    protected $fields = ['wrap_class' => '', 'wrap_id' => '', 'id' => '', 'class' => '', 'data' => '', 'icon' => '', 'image' => '', 'title' => '', 'message' => '', 'buttons' => '', 'dismiss' => '', 'navigation' => '', 'styles' => ''];
    /**
     * Current screen.
     *
     * @var string
     */
    protected $screen;
    /**
     * Built from a remote feed: the 'remote' arg, or a notice in the 'marketing' group.
     *
     * @var boolean
     */
    protected $remote;
    /**
     * Notice constructor.
     *
     * @param $args
     */
    public function __construct($args)
    {
        $this->screen = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
        $args = wp_parse_args($args, ['type' => 'error', 'message' => '', 'title' => '', 'icon' => '', 'image' => '', 'class' => '', 'id' => '', 'dismissible' => \false, 'dismiss' => '', 'buttons' => [], 'buttons_wrap_start' => '', 'buttons_wrap_end' => '', 'wrap_schema' => '<div {id} {class}>{icon}{title}{message}{buttons}</div>', 'nav' => \false, 'navigation' => '', 'wrap_class' => '', 'wrap_id' => '', 'data' => '', 'styles' => '', 'remote' => \false, 'group' => \false]);
        $this->type = $args['type'];
        $this->message = $args['message'];
        $this->title = $args['title'];
        $this->icon = $args['icon'];
        $this->image = $args['image'];
        $this->class = $args['class'];
        $this->id = $args['id'];
        $this->wrap_class = $args['wrap_class'];
        $this->wrap_id = $args['wrap_id'];
        $this->data = $args['data'];
        $this->dismissible = $args['dismissible'];
        $this->dismiss = $args['dismiss'];
        $this->buttons = $args['buttons'];
        $this->buttons_wrap_start = $args['buttons_wrap_start'];
        $this->buttons_wrap_end = $args['buttons_wrap_end'];
        $this->wrap_schema = $args['wrap_schema'];
        $this->nav = $args['nav'];
        $this->navigation = $args['navigation'];
        $this->styles = $args['styles'];
        $this->remote = \false;
        if (empty($args['remote']) === \false || $args['group'] === 'marketing') {
            $this->remote = \true;
        }
        NoticeFields::set_screen($this->screen);
    }
    /**
     * Display notice
     *
     * @return void
     */
    abstract public function display();
    /**
     * Replace fields in notice.
     *
     * @param string $notice
     * @param array  $fields
     *
     * @return string
     */
    public function replace_fields($notice, $fields)
    {
        if ($this->remote === \true) {
            $notice = self::fill_balanced($notice, (array) $fields);
            return self::add_v_pre(wp_kses($notice, NoticeFields::remote_allowed_tags()));
        }
        if (!empty($fields)) {
            foreach ($fields as $key => $value) {
                $notice = str_replace('{' . $key . '}', $value, $notice);
            }
            $notice = wp_kses($notice, NoticeFields::$allowed_tags);
        }
        return $notice;
    }
    /**
     * Fill the schema in one pass, each value balanced on its own, so a stray closing tag in a remote
     * field cannot close the schema's outer element (and its v-pre) early.
     *
     * @param string $schema Wrap schema.
     * @param array  $fields Field markup by key.
     *
     * @return string
     */
    public static function fill_balanced($schema, $fields)
    {
        $pairs = [];
        foreach ($fields as $key => $value) {
            $pairs['{' . $key . '}'] = force_balance_tags((string) $value);
        }
        return strtr((string) $schema, $pairs);
    }
    /**
     * Add v-pre over the whole notice, so a Vue root it is printed in leaves its text uncompiled.
     * Runs after wp_kses(), which would strip the attribute. The schema's own element takes it only when
     * it is the notice's single root and a div (no start tag closes a div early); otherwise a wrapper does.
     *
     * @param string $notice Notice markup.
     *
     * @return string
     */
    public static function add_v_pre($notice)
    {
        $notice = (string) $notice;
        if (self::single_div_root($notice) === \true) {
            return (string) preg_replace('/^(\s*<div)(?=[\s>])/i', '$1 v-pre', $notice, 1);
        }
        return '<div v-pre>' . $notice . '</div>';
    }
    /**
     * Whether the markup parses as exactly one div element with nothing beside it.
     *
     * @param string $html Markup.
     *
     * @return boolean
     */
    private static function single_div_root($html)
    {
        if (preg_match('/^\s*<div[\s>]/i', $html) !== 1 || class_exists('DOMDocument') === \false) {
            return \false;
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(\true);
        $doc->loadHTML('<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $body = $doc->getElementsByTagName('body')->item(0);
        if ($body === null) {
            return \false;
        }
        $roots = 0;
        foreach ($body->childNodes as $node) {
            if ($node->nodeType === \XML_ELEMENT_NODE) {
                $roots++;
            } else if ($node->nodeType === \XML_TEXT_NODE && trim($node->textContent) !== '') {
                return \false;
            }
        }
        return $roots === 1;
    }
}
