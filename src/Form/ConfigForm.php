<?php
declare(strict_types=1);

namespace Obraa\Form;

use Laminas\Form\Element;
use Laminas\Form\Form;
use Obraa\Service\ObraaClient;

class ConfigForm extends Form
{
    public function init(): void
    {
        $this->add([
            'name' => 'obraa_api_token',
            'type' => Element\Password::class,
            'options' => [
                'label' => 'OBRAA API Token', // @translate
                'info' => 'Partner API token from https://obraa.org/organization (starts with ob_partner_). Leave blank to keep your existing saved token.', // @translate
            ],
            'attributes' => [
                'id' => 'obraa_api_token',
                'autocomplete' => 'off',
                'required' => false,
            ],
        ]);

        $this->add([
            'name' => 'obraa_clear_token',
            'type' => Element\Checkbox::class,
            'options' => [
                'label' => 'Disconnect and clear saved OBRAA API token', // @translate
                'info' => 'Check this box and save to remove your stored OBRAA token without uninstalling the module.', // @translate
            ],
            'attributes' => [
                'id' => 'obraa_clear_token',
            ],
        ]);

        $this->add([
            'name' => 'obraa_public_base_url',
            'type' => Element\Url::class,
            'options' => [
                'label' => 'Public Omeka S Site URL', // @translate
                'info' => 'Your public website root URL (for example https://collection.mymuseum.org). Used so background sync jobs build valid public links.', // @translate
            ],
            'attributes' => [
                'id' => 'obraa_public_base_url',
                'required' => false,
                'placeholder' => 'https://collection.mymuseum.org',
            ],
        ]);

        $this->add([
            'name' => 'obraa_site_slug',
            'type' => Element\Text::class,
            'options' => [
                'label' => 'Preferred Omeka S Site Slug (optional)', // @translate
                'info' => 'Leave blank to use the first public site assigned to each item.', // @translate
            ],
            'attributes' => [
                'id' => 'obraa_site_slug',
                'required' => false,
            ],
        ]);

        $this->add([
            'name' => 'obraa_auto_sync',
            'type' => Element\Checkbox::class,
            'options' => [
                'label' => 'Automatically sync public items when saved', // @translate
                'info' => 'Send public item metadata to OBRAA for Internet Archive backup, AI opt-out, and discovery whenever an item is created or updated.', // @translate
            ],
            'attributes' => [
                'id' => 'obraa_auto_sync',
            ],
        ]);

        $this->add([
            'name' => 'obraa_auto_mint_ark',
            'type' => Element\Checkbox::class,
            'options' => [
                'label' => 'Create free permanent links (ARKs) for items without an ID', // @translate
                'info' => 'Optional. When an item has an uploaded file checksum but no DOI, ARK, or ISBN yet, OBRAA assigns a free permanent link and appends it to dcterms:identifier without touching your local accession numbers.', // @translate
            ],
            'attributes' => [
                'id' => 'obraa_auto_mint_ark',
            ],
        ]);

        $this->add([
            'name' => 'obraa_tdm_reservation',
            'type' => Element\Checkbox::class,
            'options' => [
                'label' => 'Opt out of AI training and scraping by default', // @translate
                'info' => 'Signals to AI crawlers that your public items are not available for commercial AI training.', // @translate
            ],
            'attributes' => [
                'id' => 'obraa_tdm_reservation',
            ],
        ]);

        $this->add([
            'name' => 'obraa_emit_ai_headers',
            'type' => Element\Checkbox::class,
            'options' => [
                'label' => 'Add AI opt-out headers directly to public Omeka S item pages', // @translate
                'info' => 'Sends standard AI opt-out HTTP headers on your own Omeka S item pages whenever AI opt-out is enabled.', // @translate
            ],
            'attributes' => [
                'id' => 'obraa_emit_ai_headers',
            ],
        ]);

        $this->add([
            'name' => 'obraa_ai_disclosure',
            'type' => Element\Select::class,
            'options' => [
                'label' => 'Default AI Disclosure Tag', // @translate
                'value_options' => [
                    'none' => 'Human-created (no AI)',
                    'editorial_assist' => 'Editorial or transcription assist',
                    'computational_tool' => 'Computational analysis tool',
                    'synthetic' => 'AI-generated or synthetic',
                ],
            ],
            'attributes' => [
                'id' => 'obraa_ai_disclosure',
            ],
        ]);

        $this->add([
            'name' => 'obraa_tombstone_on_delete',
            'type' => Element\Checkbox::class,
            'options' => [
                'label' => 'Mark deleted items as withdrawn in OBRAA', // @translate
                'info' => 'When a synced item is deleted from Omeka S, leaves a clean withdrawal notice instead of a broken link.', // @translate
            ],
            'attributes' => [
                'id' => 'obraa_tombstone_on_delete',
            ],
        ]);

        $this->add([
            'name' => 'obraa_properties',
            'type' => Element\Text::class,
            'options' => [
                'label' => 'Metadata fields to check for existing IDs', // @translate
                'info' => 'Comma-separated Omeka S property terms (default: dcterms:identifier, bibo:doi, bibo:isbn, bibo:issn).', // @translate
            ],
            'attributes' => [
                'id' => 'obraa_properties',
                'value' => 'dcterms:identifier, bibo:doi, bibo:isbn, bibo:issn',
            ],
        ]);

        $this->add([
            'name' => 'obraa_api_url',
            'type' => Element\Url::class,
            'options' => [
                'label' => 'OBRAA API URL (advanced)', // @translate
                'info' => 'Default: https://dx.obraa.org', // @translate
            ],
            'attributes' => [
                'id' => 'obraa_api_url',
                'required' => false,
                'placeholder' => ObraaClient::DEFAULT_API_URL,
            ],
        ]);

        $this->add([
            'name' => 'obraa_timeout_seconds',
            'type' => Element\Number::class,
            'options' => [
                'label' => 'HTTP Timeout (seconds)', // @translate
            ],
            'attributes' => [
                'id' => 'obraa_timeout_seconds',
                'min' => 2,
                'max' => 30,
                'value' => 10,
            ],
        ]);

        $this->add([
            'name' => 'obraa_sync_existing_now',
            'type' => Element\Checkbox::class,
            'options' => [
                'label' => 'Sync all existing public items now (background job)', // @translate
                'info' => 'Check this box and click Submit to queue a one-time background sync of your existing public Omeka S items.', // @translate
            ],
            'attributes' => [
                'id' => 'obraa_sync_existing_now',
            ],
        ]);

        $inputFilter = $this->getInputFilter();
        $inputFilter->add(['name' => 'obraa_api_token', 'required' => false, 'allow_empty' => true]);
        $inputFilter->add(['name' => 'obraa_public_base_url', 'required' => false, 'allow_empty' => true]);
        $inputFilter->add(['name' => 'obraa_site_slug', 'required' => false, 'allow_empty' => true]);
        $inputFilter->add(['name' => 'obraa_properties', 'required' => false, 'allow_empty' => true]);
        $inputFilter->add(['name' => 'obraa_api_url', 'required' => false, 'allow_empty' => true]);
    }
}
