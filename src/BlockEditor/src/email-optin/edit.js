import {__} from '@wordpress/i18n';
import {
    SelectControl,
    Notice,
    Panel,
    PanelBody,
    PanelRow,
    Spinner
} from '@wordpress/components';

import {
    useBlockProps,
    InspectorControls,
} from '@wordpress/block-editor';

import ServerSideRender from '@wordpress/server-side-render';

import {useEffect} from '@wordpress/element';

const optin_options = Object.entries(moBlockOptinCampaigns.optins).map(([id, label]) => {
    return {label, value: id}
});

function EditorContent({attributes, setAttributes}) {
    return (
        <div className="mailoptin-form-block-select-wrap">
            {
                optin_options.length === 0 ?
                    <Notice status="error" isDismissible={false}>
                        {__('No optin campaign found. Please create one', 'mailoptin')}
                    </Notice> :
                    <OptinSelectField attributes={attributes} setAttributes={setAttributes}/>
            }
        </div>
    );
}

function OptinSelectField({attributes, setAttributes}) {
    return <SelectControl
        label={__('Select an optin campaign', 'mailoptin')}
        options={[
            {label: "––––"},
            ...optin_options
        ]}
        onChange={(optin) => setAttributes({optin})}
        value={attributes.optin}
    />
}

export default function Edit({attributes, setAttributes}) {
    // Blocks used to keep the optin in "id", as its numeric ID and later as its UUID. WPML never sends an
    // attribute named "id" to translation, so move it to "optin". This runs here, not as a block
    // migration, because WordPress only saves a migrated block if something else in the content changes.
    useEffect(() => {
        const {id, optin} = attributes;
        if (!id) return;

        const idToUuid = moBlockOptinCampaigns.idToUuid || {};
        setAttributes({optin: optin || idToUuid[id] || id, id: undefined});
    }, [attributes.id]);

    return (
        <div {...useBlockProps()}>
            <InspectorControls key="setting">
                <Panel>
                    <PanelBody initialOpen={true} title={__('Optin Campaign', 'mailoptin')}>
                        <PanelRow>
                            <OptinSelectField attributes={attributes} setAttributes={setAttributes}/>
                        </PanelRow>
                    </PanelBody>
                </Panel>
            </InspectorControls> {
            (optin_options.length === 0 || !attributes.optin) ?
                <EditorContent setAttributes={setAttributes} attributes={attributes}/> :
                <ServerSideRender
                    LoadingResponsePlaceholder={Spinner}
                    block="mailoptin/email-optin"
                    attributes={attributes}
                />
        }
        </div>
    );
}
