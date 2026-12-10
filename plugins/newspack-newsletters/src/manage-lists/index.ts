import { initManageLists } from './manage-lists';

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', () => initManageLists() );
} else {
	initManageLists();
}
