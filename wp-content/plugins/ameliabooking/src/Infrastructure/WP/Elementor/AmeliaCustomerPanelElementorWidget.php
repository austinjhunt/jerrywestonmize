<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace Elementor;

use AmeliaBooking\Infrastructure\WP\Translations\BackendStrings;

/**
 * Class AmeliaCustomerPanelElementorWidget
 *
 * @package AmeliaBooking\Infrastructure\WP\Elementor
 */
class AmeliaCustomerPanelElementorWidget extends Widget_Base
{
    public function get_name()
    {
        return 'ameliacustomerpanel';
    }

    public function get_title()
    {
        return AmeliaElementorWhiteLabelHelper::label(BackendStrings::get('customer_cabinet_gutenberg_block')['title']);
    }

    public function get_icon()
    {
        return AmeliaElementorWhiteLabelHelper::icon();
    }

    public function get_categories()
    {
        return [ 'amelia-elementor' ];
    }
    protected function register_controls()
    {

        $this->start_controls_section(
            'amelia_customer_panel_section',
            [
                'label' => '<div class="amelia-elementor-content"><p class="amelia-elementor-content-title">'
                    . AmeliaElementorWhiteLabelHelper::label(BackendStrings::get('customer_cabinet_gutenberg_block')['title'])
                    . '</p><br><p class="amelia-elementor-content-p">'
                    . AmeliaElementorWhiteLabelHelper::label(BackendStrings::get('customer_cabinet_gutenberg_block')['description'])
                    . '</p>',
            ]
        );
        $this->add_control(
            'appointments',
            [
                'label' => BackendStrings::get('appointments'),
                'type' => Controls_Manager::SWITCHER,
                'default' => 'yes',
                'label_on' => BackendStrings::get('yes'),
                'label_off' => BackendStrings::get('no'),
            ]
        );
        $this->add_control(
            'events',
            [
                'label' => BackendStrings::get('events'),
                'type' => Controls_Manager::SWITCHER,
                'default' => 'yes',
                'label_on' => BackendStrings::get('yes'),
                'label_off' => BackendStrings::get('no'),
            ]
        );
        $this->add_control(
            'load_manually',
            [
                'label' => BackendStrings::get('manually_loading'),
                'label_block' => true,
                'type' => Controls_Manager::TEXT,
                'placeholder' => '',
                'description' => BackendStrings::get('manually_loading_description'),
            ]
        );
        $this->end_controls_section();
    }

    protected function render(): void
    {
        if (Plugin::$instance->editor->is_edit_mode()) {
            echo AmeliaElementorPreviewHelper::render(
                'cp-preview.svg',
                'cp-mobile-preview.svg',
                BackendStrings::get('customer_cabinet_gutenberg_block')['title']
            );
            return;
        }

        $settings     = $this->get_settings_for_display();
        $appointments = $settings['appointments'] ? ' appointments=1' : '';
        $trigger      = $settings['load_manually'] !== '' ? ' trigger=' . $settings['load_manually'] : '';
        $events       = $settings['events'] ? ' events=1' : '';
        if ($settings['appointments'] || $settings['events']) {
            echo esc_html('[' . AmeliaElementorWhiteLabelHelper::shortcodeTag('customer_panel', 'ameliacustomerpanel') .
                $trigger . $appointments . $events . ']');
        } else {
            echo esc_html(BackendStrings::get('notice_panel'));
        }
    }
}
