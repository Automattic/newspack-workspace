/**
 * Data printed by `Newspack_Newsletters_Subscription::enqueue_manage_lists_script()`.
 */
interface NewspackNewslettersManageListsData {
	ajaxUrl: string;
	action: string;
}

/**
 * The subset of newspack-plugin's `window.newspackUI` this script uses.
 */
interface NewspackUIGlobal {
	notices?: {
		createNotice?: ( message: string, type?: string ) => unknown;
	};
}

interface Window {
	newspackNewslettersManageLists?: NewspackNewslettersManageListsData;
	newspackUI?: NewspackUIGlobal;
}
