import { setupSlider } from './slider';

const configuration = { buttonColor: '' };
const NativeResizeObserver = window.ResizeObserver;

let resizeCallbacks = [];

const render = width => {
	document.body.innerHTML = `
		<div class="wpbnbd">
			<div class="wpbnbd__tiers__options">
				<div class="wpbnbd__tiers__tier"></div>
				<div class="wpbnbd__tiers__tier"></div>
				<div class="wpbnbd__tiers__tier"></div>
			</div>
			<ul class="wpbnbd__tiers__options__dots"><li></li><li></li><li></li></ul>
		</div>
	`;
	const parentEl = document.querySelector( '.wpbnbd' );
	const optionsEl = parentEl.querySelector( '.wpbnbd__tiers__options' );
	// In slider mode each tier is 80% of the row.
	const setWidth = value => {
		Object.defineProperty( optionsEl, 'clientWidth', { value, configurable: true } );
		Array.from( optionsEl.children ).forEach( tierEl =>
			Object.defineProperty( tierEl, 'clientWidth', { value: value * 0.8, configurable: true } )
		);
	};
	setWidth( width );
	optionsEl.scrollTo = jest.fn();
	return { parentEl, optionsEl, setWidth };
};

const resizeBlock = () => resizeCallbacks.forEach( callback => callback() );

describe( 'tiers-based slider', () => {
	beforeEach( () => {
		resizeCallbacks = [];
		window.ResizeObserver = class {
			constructor( callback ) {
				resizeCallbacks.push( callback );
			}
			observe() {}
			disconnect() {}
		};
	} );

	afterEach( () => {
		window.ResizeObserver = NativeResizeObserver;
	} );

	it( 'starts on the middle tier', () => {
		const { parentEl, optionsEl } = render( 400 );
		setupSlider( parentEl, configuration );
		expect( optionsEl.scrollTo ).toHaveBeenLastCalledWith( 320, 0 );
	} );

	it( 'measures the tiers again when the block changes width without the window resizing', () => {
		const { parentEl, optionsEl, setWidth } = render( 500 );
		setupSlider( parentEl, configuration );
		setWidth( 300 );
		resizeBlock();
		expect( optionsEl.scrollTo ).toHaveBeenLastCalledWith( 240, 0 );
	} );

	it( 'leaves the row alone when its width stays the same', () => {
		const { parentEl, optionsEl } = render( 400 );
		setupSlider( parentEl, configuration );
		optionsEl.scrollTo.mockClear();
		resizeBlock();
		expect( optionsEl.scrollTo ).not.toHaveBeenCalled();
	} );

	it( 'measures the tiers again on window resize without ResizeObserver', () => {
		window.ResizeObserver = undefined;
		const { parentEl, optionsEl, setWidth } = render( 500 );
		setupSlider( parentEl, configuration );
		setWidth( 300 );
		window.dispatchEvent( new Event( 'resize' ) );
		expect( optionsEl.scrollTo ).toHaveBeenLastCalledWith( 240, 0 );
	} );
} );
