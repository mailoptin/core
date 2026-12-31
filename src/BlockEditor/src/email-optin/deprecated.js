import {useBlockProps} from '@wordpress/block-editor';

export default [
    // The block used to save a shortcode in the page, which render.php never used.
    {
        attributes: {
            id: {type: 'string'}
        },
        save({attributes: {id}}) {
            return (
                <div {...useBlockProps.save()}>
                    {typeof id === 'undefined' ? '' : `[mo-optin-form id=${id}]`}
                </div>
            );
        }
    }
];
