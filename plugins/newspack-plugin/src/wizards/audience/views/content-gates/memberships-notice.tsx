/**
 * Warning shown on every screen that edits content gates while WooCommerce
 * Memberships is active, because Memberships then decides who can read what.
 * Without it, a gate looks live in the list and the editor. The default wording
 * holds on every Access Control screen; a screen whose gates take no effect at all
 * can supply its own message.
 */

/**
 * WordPress dependencies.
 */
import { __ } from '@wordpress/i18n';
import { Notice } from '@wordpress/components';

/**
 * Internal dependencies.
 */
import { WizardBanner } from '../../../../../packages/components/src';

// Read at render rather than at module scope, so a test can set the value per case.
export const isMembershipsActive = () => Boolean( window.newspackAudienceContentGates?.memberships_active );

// Deliberately general: what still applies under Memberships differs by screen
// (for example blocks with access rules, content gifting, the countdown banner), and no
// single sentence names it all accurately.
const getAccessControlMessage = () =>
	__(
		'WooCommerce Memberships is active on this site, so it controls who can read what. Some Access Control settings won’t take effect until Memberships is deactivated.',
		'newspack-plugin'
	);

export const MembershipsNotice = ( { message }: { message?: string } ) => {
	if ( ! isMembershipsActive() ) {
		return null;
	}
	return (
		<WizardBanner>
			<Notice status="warning" isDismissible={ false } spokenMessage="" className="newspack-wizard__memberships-notice">
				{ message || getAccessControlMessage() }
			</Notice>
		</WizardBanner>
	);
};

/**
 * Wrap a wizard section so it shows the Memberships warning above its content.
 *
 * The notice fills the wizard's banner slot, which only exists inside the Wizard,
 * so it has to render from within a section rather than beside the Wizard.
 *
 * Call at module scope, as with `requireAudienceManagement()`: each call mints a new
 * component type, and a type that changes between renders remounts the section.
 *
 * @param Section The wizard section to wrap.
 * @param message The screen's own warning; defaults to the Access Control wording.
 */
export const withMembershipsNotice = < P extends object >( Section: React.ComponentType< P >, message?: string ) => {
	const WithNotice = ( props: P ) => (
		<>
			<MembershipsNotice message={ message } />
			<Section { ...props } />
		</>
	);
	WithNotice.displayName = `WithMembershipsNotice(${ Section.displayName || Section.name || 'Section' })`;
	return WithNotice;
};
