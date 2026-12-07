type Dependencies = Record< string, { isActive: boolean; label: string } >;

type StatusLabels =
	| 'success'
	| 'error'
	| 'error-dependencies'
	| 'error-preflight'
	| 'error-request' // 404, 500
	| 'pending'
	| 'pending-install'
	| 'idle';

type Status = {
	label: string;
	statuses?: Partial< Record< StatusLabels, string > >;
	isPreflightValid?: boolean;
	configLink: string;
	endpoint: string;
	dependencies?: Dependencies;
	/** Whether the endpoint's parsed JSON response shows the feature working. */
	then: ( response: unknown ) => boolean;
};

type Statuses = {
	[ k: string ]: Status;
};

type SiteActionModal = {
	onRequestClose: ( a: boolean ) => void;
	onSuccess: ( a: Record< string, unknown > ) => void;
	plugins: string[];
};
