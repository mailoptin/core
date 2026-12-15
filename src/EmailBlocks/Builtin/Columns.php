<?php

namespace MailOptin\Core\EmailBlocks\Builtin;

use MailOptin\Core\EmailBlocks\AbstractBlock;
use MailOptin\Core\EmailBlocks\Fields;
use MailOptin\Core\EmailBlocks\Mjml;
use MailOptin\Core\EmailBlocks\Style;

/**
 * Two or three columns side by side, each holding its own blocks. Saved as
 * {id, type: "columns", settings, columns: [[blocks], [blocks], ...]}. Columns don't go inside
 * columns. On phones they stack, unless turned off.
 */
class Columns extends AbstractBlock
{
    const LAYOUTS = [
        '50-50'    => [50, 50],
        '33-67'    => [33, 67],
        '67-33'    => [67, 33],
        '33-33-33' => [33.33, 33.33, 33.33],
    ];

    public function id()
    {
        return 'columns';
    }

    public function title()
    {
        return __('Columns', 'mailoptin');
    }

    public function icon()
    {
        return 'columns';
    }

    public function description()
    {
        return __('Put elements side by side.', 'mailoptin');
    }

    public function fields()
    {
        return [
            'columns_layout'     => [
                'type'    => 'select',
                'label'   => __('Layout', 'mailoptin'),
                'choices' => [
                    '50-50'    => __('Two equal columns', 'mailoptin'),
                    '33-67'    => __('Narrow, then wide', 'mailoptin'),
                    '67-33'    => __('Wide, then narrow', 'mailoptin'),
                    '33-33-33' => __('Three equal columns', 'mailoptin'),
                ],
                'default' => '50-50',
            ],
            'columns_gap'        => ['type' => 'range', 'label' => __('Space between columns (px)', 'mailoptin'), 'min' => 0, 'max' => 40, 'step' => 2, 'default' => '20'],
            'columns_valign'     => [
                'type'    => 'select',
                'label'   => __('Line up', 'mailoptin'),
                'choices' => ['top' => __('At the top', 'mailoptin'), 'middle' => __('In the middle', 'mailoptin')],
                'default' => 'top',
            ],
            'columns_stack'      => ['type' => 'checkbox', 'label' => __('Stack the columns on phones', 'mailoptin'), 'default' => true],
            'columns_background' => ['type' => 'color_picker', 'label' => __('Background color', 'mailoptin'), 'default' => ''],
            'block_padding'      => ['type' => 'dimension', 'label' => __('Padding', 'mailoptin'), 'default' => ['top' => '0', 'bottom' => '0', 'right' => '0', 'left' => '0']],
        ];
    }

    /**
     * The space each column gives its blocks, in pixels: its share of the section (less the
     * section's padding), less the space between columns. Blocks are drawn to fit it.
     *
     * @return int[]
     */
    public static function pixel_widths($settings, $container = 570)
    {
        $padding = Mjml::padding($settings['block_padding'] ?? []);
        $inner   = max(0, $container - $padding['pad_l'] - $padding['pad_r']);
        $widths  = self::widths($settings['columns_layout'] ?? '');
        $half    = self::half_gap($settings);

        // Every column has half the gap on each side.
        return array_map(function ($width) use ($inner, $half) {
            return max(20, (int)floor($inner * $width / 100 - 2 * $half));
        }, $widths);
    }

    protected static function half_gap($settings)
    {
        return (int)floor(min(40, absint($settings['columns_gap'] ?? 20)) / 2);
    }

    /**
     * @return float[] each column's width in percent
     */
    public static function widths($layout)
    {
        return self::LAYOUTS[$layout] ?? self::LAYOUTS['50-50'];
    }

    /**
     * Each column's Outlook cell, keyed as the build names it ("w33_33"): whole pixels, rounded as
     * MJML does. Rounding can make them add up to more than the space they share (33/33/33 in 530px
     * gives 3 x 177 = 531), which pushes Outlook's table wider, so then they are rounded down instead.
     *
     * @return array[] per column: 'key' and 'width'
     */
    public static function outlook_widths($layout, $inner)
    {
        $shares = self::widths($layout);
        $cells  = array_map(function ($width) use ($inner) {
            return (int)round($inner * $width / 100);
        }, $shares);

        if (array_sum($cells) > $inner) {
            $cells = array_map(function ($width) use ($inner) {
                return (int)floor($inner * $width / 100);
            }, $shares);
        }

        return array_map(function ($width, $cell) {
            return ['key' => str_replace('.', '_', Mjml::number($width)), 'width' => $cell];
        }, $shares, $cells);
    }

    public function render($settings, $context, Style $style, $id)
    {
        return $this->render_columns($settings, [], $id, $style->width);
    }

    /**
     * From MJML: a section of columns that sit side by side, and stack on phones unless turned off
     * (an mj-group). Outlook gets fixed-width cells.
     *
     * @param array $settings merged over the defaults
     * @param string[] $columns each column's rows (<tr>s), already drawn to fit pixel_widths()
     * @param int $container the width it is drawn in
     */
    public function render_columns($settings, $columns, $id, $container = 570)
    {
        $layout  = isset(self::LAYOUTS[$settings['columns_layout'] ?? '']) ? $settings['columns_layout'] : '50-50';
        $valign  = 'middle' === ($settings['columns_valign'] ?? '') ? 'middle' : 'top';
        $padding = Mjml::padding($settings['block_padding'] ?? []);
        $inner   = max(0, $container - $padding['pad_l'] - $padding['pad_r']);
        $bg      = Fields::color($settings['columns_background'] ?? '');

        $values = $padding + [
            'container'   => $container,
            'inner_width' => $inner,
            'half_gap'    => self::half_gap($settings),
            'background'  => esc_attr('' !== $bg ? $bg : 'transparent'),
        ];

        foreach (self::outlook_widths($layout, $inner) as $i => $cell) {
            $values['w' . $cell['key']] = $cell['width'];
            $values['col' . $i]         = $columns[$i] ?? '';
        }

        $name = 'columns-' . $layout . '-' . $valign . (empty($settings['columns_stack']) ? '-nostack' : '');

        return '<tr><td style="padding:0;">' . Mjml::fill($name, $values) . '</td></tr>';
    }

    public function group()
    {
        return 'layout';
    }

    public function palette_icon()
    {
        return 'columns';
    }
}
