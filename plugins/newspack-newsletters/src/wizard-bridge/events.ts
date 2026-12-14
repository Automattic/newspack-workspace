export const EVENT_NAMESPACE = 'newspack-newsletters';

export const EVENTS = {
	BRIDGE_MOUNTED: `${ EVENT_NAMESPACE }:bridge-mounted`,
	OPEN_MODAL: `${ EVENT_NAMESPACE }:open-local-list-modal`,
	OPEN_CONFIRM_DELETE: `${ EVENT_NAMESPACE }:open-local-list-confirm-delete`,
	LOCAL_LIST_SAVED: `${ EVENT_NAMESPACE }:local-list-saved`,
	LOCAL_LIST_DELETED: `${ EVENT_NAMESPACE }:local-list-deleted`,
	OPEN_SECTION_MODAL: `${ EVENT_NAMESPACE }:open-section-modal`,
	OPEN_SECTION_CONFIRM_DELETE: `${ EVENT_NAMESPACE }:open-section-confirm-delete`,
	SECTION_SAVED: `${ EVENT_NAMESPACE }:section-saved`,
	SECTION_DELETED: `${ EVENT_NAMESPACE }:section-deleted`,
};
