import './segmented-control';
import './tabs';
import notices from './notices';
import { announce } from './announce';
import { setupModal } from './modals';
import { connectDrawerTrigger, openDrawer } from './drawers';
import './dropdowns';
import './accordions';
import './password-toggle';
import './scroll-edges';

// Public API.
window.newspackUI = window.newspackUI || {};
window.newspackUI.notices = notices;
window.newspackUI.announce = announce;
window.newspackUI.openDrawer = openDrawer;
window.newspackUI.connectDrawerTrigger = connectDrawerTrigger;
window.newspackUI.setupModal = setupModal;
