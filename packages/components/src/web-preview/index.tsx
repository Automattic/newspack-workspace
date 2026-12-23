/**
 * WordPress dependencies.
 */
import { useConstrainedTabbing, useFocusOnMount, useFocusReturn, useMergeRefs } from '@wordpress/compose';
import { Component, createRef, Fragment, createPortal, useEffect, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { close, desktop, mobile, tablet, check } from '@wordpress/icons';
import { Button, DropdownMenu, MenuItem } from '@wordpress/components';

/**
 * Internal dependencies.
 */
import { Waiting } from '../';
import './style.scss';

/**
 * External dependencies.
 */
import classnames from 'classnames';

type WebPreviewProps = {
	/** The URL to preview. */
	url: string;
	/** Label of the button that opens the preview. */
	label: React.ReactNode;
	/** Called with the iframe element once the previewed page has loaded. */
	onLoad: ( iframe: HTMLIFrameElement | null ) => void;
	/** Title displayed in the preview toolbar. */
	title?: string;
	/** Variant of the button that opens the preview. */
	variant?: React.ComponentProps< typeof Button >[ 'variant' ];
	/** Called when the preview is closed. */
	onClose?: () => void;
	/** Called right before the preview modal renders. */
	beforeLoad?: () => void;
	/**
	 * Inversion of control - let the caller render
	 * the button that will trigger the modal
	 */
	renderButton?: ( props: { showPreview: () => void } ) => React.ReactNode;
};

type WebPreviewState = {
	device: 'desktop' | 'tablet' | 'phone';
	loaded: boolean;
	isPreviewVisible: boolean;
};

/**
 * Same exceptions as the WordPress Modal, which hides the page behind it this way because `aria-modal` support is uneven.
 */
const ALWAYS_EXPOSED_SELECTOR =
	'script, [hidden], [aria-hidden], [aria-live], [role="alert"], [role="status"], [role="log"], [role="marquee"], [role="timer"]';

type PreviewDialogProps = {
	children: React.ReactNode;
	className: string;
	label: string;
	onClose: () => void;
};

/**
 * Dialog holding the preview. Keeps keyboard focus inside while mounted, and returns it to the opener on unmount.
 */
const PreviewDialog = ( { children, className, label, onClose }: PreviewDialogProps ) => {
	const dialogRef = useRef< HTMLDivElement >( null );
	const ref = useMergeRefs( [ dialogRef, useConstrainedTabbing(), useFocusReturn(), useFocusOnMount( true ) ] );

	useEffect( () => {
		const hidden = Array.from( document.body.children ).filter(
			element => ! element.contains( dialogRef.current ) && ! element.matches( ALWAYS_EXPOSED_SELECTOR )
		);
		hidden.forEach( element => element.setAttribute( 'aria-hidden', 'true' ) );
		return () => hidden.forEach( element => element.removeAttribute( 'aria-hidden' ) );
	}, [] );

	const handleKeyDown = ( event: React.KeyboardEvent ) => {
		if ( event.key === 'Escape' && ! event.defaultPrevented ) {
			event.preventDefault();
			event.stopPropagation();
			onClose();
		}
	};

	return (
		<>
			{ /* eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions */ }
			<div ref={ ref } className={ className } role="dialog" aria-modal="true" aria-label={ label } tabIndex={ -1 } onKeyDown={ handleKeyDown }>
				{ children }
			</div>
			{ /* Key presses inside the iframe never reach the dialog, so this catches focus tabbing out of its end. */ }
			<div className="newspack-web-preview__focus-guard" tabIndex={ 0 } aria-hidden="true" onFocus={ () => dialogRef.current?.focus() } />
		</>
	);
};

/**
 * Web Preview. A component to preview a website in an iframe, with device sizing options.
 */
class WebPreview extends Component< WebPreviewProps, WebPreviewState > {
	static defaultProps = {
		url: '//newspack.com',
		label: __( 'Preview', 'newspack-plugin' ),
		onLoad: () => {},
	};

	state: WebPreviewState = {
		device: 'desktop',
		loaded: false,
		isPreviewVisible: false,
	};

	iframeRef: React.RefObject< HTMLIFrameElement >;

	constructor( props: WebPreviewProps ) {
		super( props );
		this.iframeRef = createRef();
	}

	/**
	 * Add or remove applicable body classes
	 */
	componentDidUpdate() {
		document.body.classList.toggle( 'newspack-web-preview--open', this.state.isPreviewVisible );
	}

	/**
	 * Clean up body classes on unmount
	 */
	componentWillUnmount() {
		document.body.classList.remove( 'newspack-web-preview--open' );
	}

	/**
	 * Close the preview modal
	 */
	closePreview = () => {
		const { onClose = () => {} } = this.props;
		onClose();
		this.setState( { isPreviewVisible: false, loaded: false } );
	};

	/**
	 * Create JSX for the modal
	 */
	getWebPreviewModal = () => {
		const { beforeLoad = () => {}, url, title } = this.props;
		const { device, loaded, isPreviewVisible } = this.state;

		if ( ! isPreviewVisible ) {
			return null;
		}

		const classes = classnames( 'newspack-web-preview', device, loaded && 'is-loaded' );
		let icon = mobile;
		if ( device === 'desktop' ) {
			icon = desktop;
		} else if ( device === 'tablet' ) {
			icon = tablet;
		}
		beforeLoad();
		return createPortal(
			<PreviewDialog className={ classes } label={ title || __( 'Preview', 'newspack-plugin' ) } onClose={ this.closePreview }>
				<div className="newspack-web-preview__interior">
					<div className={ classnames( 'newspack-web-preview__toolbar', ! title && 'newspack-web-preview__toolbar--no-title' ) }>
						{ title && (
							<div className="newspack-web-preview__toolbar-left">
								<h3>{ title }</h3>
							</div>
						) }
						<div className="newspack-web-preview__toolbar-right">
							<DropdownMenu icon={ icon } label={ __( 'Preview Size', 'newspack-plugin' ) } popoverProps={ { inline: true } }>
								{ ( { onClose: onDropdownClose } ) => (
									<>
										<MenuItem
											icon={ device === 'desktop' ? check : null }
											role="menuitemradio"
											isSelected={ device === 'desktop' }
											onClick={ () => {
												this.setState( {
													device: 'desktop',
												} );
												onDropdownClose();
											} }
										>
											{ __( 'Desktop', 'newspack-plugin' ) }
										</MenuItem>
										<MenuItem
											icon={ device === 'tablet' ? check : null }
											role="menuitemradio"
											isSelected={ device === 'tablet' }
											onClick={ () => {
												this.setState( {
													device: 'tablet',
												} );
												onDropdownClose();
											} }
										>
											{ __( 'Tablet', 'newspack-plugin' ) }
										</MenuItem>
										<MenuItem
											icon={ device === 'phone' ? check : null }
											role="menuitemradio"
											isSelected={ device === 'phone' }
											onClick={ () => {
												this.setState( {
													device: 'phone',
												} );
												onDropdownClose();
											} }
										>
											{ __( 'Phone', 'newspack-plugin' ) }
										</MenuItem>
									</>
								) }
							</DropdownMenu>
							<Button onClick={ this.closePreview } icon={ close } label={ __( 'Close Preview', 'newspack-plugin' ) } />
						</div>
					</div>
					<div className="newspack-web-preview__content">
						{ ! loaded && (
							<div className="newspack-web-preview__is-waiting">
								<Waiting isLeft />
								{ __( 'Loading…', 'newspack-plugin' ) }
							</div>
						) }
						<iframe
							ref={ this.iframeRef }
							title="web-preview"
							src={ url }
							onLoad={ () => {
								this.setState( { loaded: true } );
								this.props.onLoad( this.iframeRef.current );
							} }
						/>
					</div>
				</div>
			</PreviewDialog>,
			document.body
		);
	};

	showPreview = () => {
		this.setState( { isPreviewVisible: true } );
	};

	/**
	 * Render.
	 */
	render() {
		const { label, variant, renderButton } = this.props;

		return (
			<Fragment>
				{ renderButton ? (
					renderButton( { showPreview: this.showPreview } )
				) : (
					<Button variant={ variant } onClick={ this.showPreview } tabIndex={ 0 }>
						{ label }
					</Button>
				) }
				{ this.getWebPreviewModal() }
			</Fragment>
		);
	}
}

export default WebPreview;
