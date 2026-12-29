/**
 * L1 — Group detail (admin management).
 *
 * The publisher-facing counterpart to the owner's My Account group page. Members
 * and Invitations are sortable DataViews tables; an admin can invite on behalf of
 * the owner, add people directly, remove members, manage invitations, adjust the
 * seat limit, change who manages the group and hand the group to a new owner.
 *
 * THE ROLE MODEL IS ENFORCED SERVER-SIDE, NOT HERE. Owner-only may promote or
 * demote a manager (Group_Subscription::user_can_manage_roles()), and a manager
 * may never remove a peer manager (::can_actor_remove_member()). This screen
 * mirrors those rules so it does not offer what would be refused, but an admin
 * reaching this screen has already passed `manage_options`, and every write is
 * re-authorised by the endpoint. Nothing here is a security boundary.
 */

/**
 * WordPress dependencies.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { useDispatch } from '@wordpress/data';
import { filterSortAndPaginate } from '@wordpress/dataviews';
import { Dropdown, MenuGroup, MenuItem, Snackbar } from '@wordpress/components';
import { Badge, Stack } from '@wordpress/ui';

/**
 * Internal dependencies.
 */
import { Button, DataViews, Notice, Router, StatusIndicator, TableCard, Waiting } from '../../../../packages/components/src';
import './style.scss';
import { WIZARD_STORE_NAMESPACE } from '../../../../packages/components/src/wizard/store';
import type { Action, Field, View } from '../../../../packages/components/src/dataviews';
import { useGroup, useGroupActions } from '../data/use-group';
import { fmtDate } from '../format';
import type { ApiError, Group, GroupActions, GroupInvite, GroupMember, OnDone } from '../types';
import { GROUP_LABEL, GROUP_LABEL_PLURAL, ROLE_LABELS, ROLE_RANK } from '../labels';
import { STATUS_LABELS, STATUS_BADGE_INTENT } from '../status';
import { pendingInvitesText, seatsRemaining, seatUsageText } from '../flows/capacity';

import AddMembersFlow from '../flows/AddMembersFlow';
import AdjustSeatsFlow from '../flows/AdjustSeatsFlow';
import CancelInviteFlow from '../flows/CancelInviteFlow';
import ChangeOwnerFlow from '../flows/ChangeOwnerFlow';
import DisableLinkFlow from '../flows/DisableLinkFlow';
import InviteMemberFlow from '../flows/InviteMemberFlow';
import RegenerateLinkFlow from '../flows/RegenerateLinkFlow';
import RemoveMemberFlow from '../flows/RemoveMemberFlow';
import RemoveOwnerSeatFlow from '../flows/RemoveOwnerSeatFlow';
import ResendInviteFlow from '../flows/ResendInviteFlow';
import SubscriptionDetailsDrawer from '../flows/SubscriptionDetailsDrawer';

const FIT_COLUMNS = [ 'status' ];

const { useHistory, useParams } = Router;

const MEMBERS_VIEW: View = {
	type: 'table',
	page: 1,
	perPage: 10,
	// Owner first, then managers, then members (ROLE_RANK ascending) — the order
	// the endpoint already returns them in.
	sort: { field: 'role', direction: 'asc' },
	search: '',
	fields: [ 'role', 'joinedAt' ],
	filters: [],
	layout: {},
	titleField: 'name',
};

const INVITES_VIEW: View = {
	type: 'table',
	page: 1,
	perPage: 10,
	sort: { field: 'sentAt', direction: 'desc' },
	search: '',
	fields: [ 'status', 'sentAt' ],
	filters: [],
	layout: {},
	titleField: 'email',
};

// Whether the group is live enough to accept member/invite changes, and whether it
// can take on new people. These gate the UI only — every write is re-authorised and
// state-gated server-side (409/404), so these never need to be a security boundary.
//
// They read the four-value status the endpoint already maps WCS onto
// (map_subscription_status), which is why they line up with the server despite
// looking simpler than is_subscription_manageable()/is_subscription_active():
//   - 'cancelled' collapses WCS cancelled + expired → both non-manageable. ✔
//   - 'active'    collapses WCS active + pending-cancel → both invite-active. ✔
//   - 'pending' / 'on-hold' are manageable but not active, matching the server. ✔
// The one state the client cannot distinguish is WCS `trash`: it maps to 'on-hold',
// so isManageable() reads true while the server refuses it. That is inert — the
// endpoint 409s — and unfixable here without a richer status field, since the map
// has already collapsed trash into on-hold before the client sees it.
//
// Both also require `canManage`, the caller's own write capability as the endpoint
// reports it. Opening this screen and writing from it are separate capabilities
// (see api_get_group), so a role can hold the first without the second; folding it
// in here disables the controls instead of letting them 403 on click.
const isManageable = ( group?: Group | null ): boolean => !! ( group && 'cancelled' !== group.status && group.canManage );
const isActive = ( group?: Group | null ): boolean => !! ( group && 'active' === group.status && group.canManage );

function GroupDetailView() {
	const { id } = useParams< { id: string } >();
	const history = useHistory();
	// The data hook's documented contract; typed here at the boundary until it is typed.
	const { group, loading, error, reload } = useGroup( id ) as { group: Group | null; loading: boolean; error: string; reload: () => void };
	const actions = useGroupActions( id ) as GroupActions;
	const { setHeaderData } = useDispatch( WIZARD_STORE_NAMESPACE );

	const [ modal, setModal ] = useState< { kind: string; members?: GroupMember[]; invites?: GroupInvite[] } | null >( null );
	const [ snackbar, setSnackbar ] = useState< { message: string } | null >( null );
	// A refused role change is worth reading twice — "no longer active" (409),
	// "only an existing member can be made a manager" (400), a 403 — so it lands in
	// a Notice that stays put, not a snackbar that auto-dismisses. `roleBusy` is
	// the in-flight guard: these are the only writes with no modal to block a
	// second click, which would otherwise fire a duplicate request.
	const [ roleError, setRoleError ] = useState( '' );
	const [ roleBusy, setRoleBusy ] = useState( false );
	const [ membersView, setMembersView ] = useState( MEMBERS_VIEW );
	const [ invitesView, setInvitesView ] = useState( INVITES_VIEW );

	const closeModal = () => setModal( null );

	// Every flow reports back through here. Mutations are awaited rather than
	// rendered optimistically (see data/use-group.js), so completing one refetches
	// the group and the screen re-renders from what the server actually stored.
	const onDone = useCallback< OnDone >(
		( message, options = {} ) => {
			if ( message ) {
				setSnackbar( { message } );
			}
			// The change may be what the refusal asked for, such as freeing a seat.
			setRoleError( '' );
			reload();
			if ( ! options.keepOpen ) {
				setModal( null );
			}
		},
		[ reload ]
	);

	const runMemberAction = useCallback(
		async ( request: () => Promise< unknown >, message: string ) => {
			setRoleBusy( true );
			setRoleError( '' );
			try {
				await request();
				onDone( message );
			} catch ( e ) {
				setRoleError( ( e as ApiError )?.message || __( 'Something went wrong.', 'newspack-plugin' ) );
			} finally {
				setRoleBusy( false );
			}
		},
		[ onDone ]
	);

	const changeRole = useCallback(
		( member: GroupMember, role: string, message: string ) => runMemberAction( () => actions.setManagerRole( member.id, role ), message ),
		[ actions, runMemberAction ]
	);

	const goToOwner = useCallback( () => {
		if ( group?.owner?.editUrl ) {
			window.location.href = group.owner.editUrl;
		}
	}, [ group ] );

	const memberRows = useMemo( () => group?.memberList || [], [ group ] );
	// Search earns its row only once the members run past one page.
	const isSearchable = memberRows.length > ( MEMBERS_VIEW.perPage as number );

	// Header: the group leads. The owner is the first row of the members table.
	useEffect( () => {
		if ( ! group ) {
			return;
		}
		const groupsHref = '#/groups';
		setHeaderData( {
			backNav: groupsHref,
			// Separate crumbs, so the group list stays a link back from here. The
			// leaf is a plain string: the page region takes its accessible name
			// from it, and markup there would be announced as "[object Object]".
			sectionName: [ { label: GROUP_LABEL_PLURAL, url: groupsHref }, { label: group.plan } ],
			// A function title renders its own badge: SectionHeader only auto-renders
			// the `badges` array for string titles.
			sectionTitle: () => (
				<>
					<span>{ group.plan }</span>
					<Badge intent={ STATUS_BADGE_INTENT[ group.status as string ] }>{ STATUS_LABELS[ group.status as string ] }</Badge>
				</>
			),
			actions: [
				{ type: 'more', label: __( 'View subscription', 'newspack-plugin' ), action: () => setModal( { kind: 'view-subscription' } ) },
			],
		} );
	}, [ group, setHeaderData ] );

	const memberFields = useMemo< Field< GroupMember >[] >(
		() => [
			{
				id: 'name',
				label: __( 'Member', 'newspack-plugin' ),
				enableGlobalSearch: true,
				getValue: ( { item } ) => item.name,
			},
			{
				id: 'email',
				label: __( 'Email', 'newspack-plugin' ),
				enableGlobalSearch: true,
				enableSorting: false,
				getValue: ( { item } ) => item.email,
				render: ( { item } ) => <span className="newspack-subscribers__email">{ item.email }</span>,
			},
			{
				id: 'role',
				label: __( 'Role', 'newspack-plugin' ),
				// Rank, not the label: sorting the strings would slot Manager below
				// Member and put the owner in the middle.
				getValue: ( { item } ) => ROLE_RANK[ item.role as string ] ?? ROLE_RANK.member,
				render: ( { item } ) => {
					if ( 'owner' === item.role ) {
						return (
							<span className="newspack-subscribers__owner-role">
								{ false === group?.ownerHoldsSeat ? __( 'Owner (no seat)', 'newspack-plugin' ) : ROLE_LABELS.owner }
							</span>
						);
					}
					if ( 'manager' === item.role ) {
						return <span className="newspack-subscribers__manager-role">{ ROLE_LABELS.manager }</span>;
					}
					return <span>{ ROLE_LABELS.member }</span>;
				},
				enableSorting: true,
			},
			{
				id: 'joinedAt',
				label: __( 'Member since', 'newspack-plugin' ),
				getValue: ( { item } ) => item.joinedAt || '',
				// The owner holds no membership record, so they have no join date.
				render: ( { item } ) => <span className="newspack-dataviews__date">{ item.joinedAt ? fmtDate( item.joinedAt ) : '—' }</span>,
				enableSorting: true,
			},
		],
		[ group?.ownerHoldsSeat ]
	);

	const openMember = useCallback(
		( member?: GroupMember ) => {
			if ( member?.id ) {
				history.push( `/subscribers/${ member.id }?from=${ encodeURIComponent( `#/groups/${ id }` ) }` );
			}
		},
		[ history, id ]
	);

	const memberActions = useMemo< Action< GroupMember >[] >(
		() => [
			{
				id: 'make-manager',
				label: __( 'Make manager', 'newspack-plugin' ),
				disabled: roleBusy,
				isEligible: item => 'member' === item.role && isManageable( group ),
				callback: items =>
					/* translators: %s: name of the member promoted to manager. */
					changeRole( items[ 0 ], 'manager', sprintf( __( '%s is now a manager.', 'newspack-plugin' ), items[ 0 ].name as string ) ),
			},
			{
				id: 'remove-manager',
				label: __( 'Remove manager', 'newspack-plugin' ),
				disabled: roleBusy,
				isEligible: item => 'manager' === item.role && isManageable( group ),
				callback: items =>
					/* translators: %s: name of the manager demoted to member. */
					changeRole( items[ 0 ], 'member', sprintf( __( '%s is no longer a manager.', 'newspack-plugin' ), items[ 0 ].name as string ) ),
			},
			{
				id: 'remove-owner-seat',
				label: __( "Remove owner's seat", 'newspack-plugin' ),
				isDestructive: true,
				isEligible: item => 'owner' === item.role && false !== group?.ownerHoldsSeat && isManageable( group ),
				callback: items => setModal( { kind: 'remove-owner-seat', members: items } ),
			},
			{
				id: 'give-owner-seat',
				label: __( 'Give owner a seat', 'newspack-plugin' ),
				disabled: roleBusy,
				isEligible: item => 'owner' === item.role && false === group?.ownerHoldsSeat && isManageable( group ),
				callback: () => runMemberAction( () => actions.setOwnerSeat( true ), __( 'The owner now has a seat.', 'newspack-plugin' ) ),
			},
			{
				id: 'remove-member',
				label: items => _n( 'Remove member', 'Remove members', items.length, 'newspack-plugin' ),
				isDestructive: true,
				supportsBulk: true,
				// The owner can never be removed from their own group.
				isEligible: item => 'owner' !== item.role && isManageable( group ),
				callback: items => setModal( { kind: 'remove', members: items } ),
			},
		],
		[ group, actions, changeRole, runMemberAction, roleBusy ]
	);

	// A search the reader can no longer see would keep the table filtered with no way
	// to clear it, so it stops applying once the members fit on one page.
	const shownMembersView = useMemo( () => ( isSearchable ? membersView : { ...membersView, search: '' } ), [ isSearchable, membersView ] );

	const { data: processedMembers, paginationInfo: membersPagination } = useMemo(
		() => filterSortAndPaginate( memberRows, shownMembersView, memberFields ),
		[ memberRows, shownMembersView, memberFields ]
	);

	const inviteRows = useMemo( () => group?.invites || [], [ group ] );

	const inviteFields = useMemo< Field< GroupInvite >[] >(
		() => [
			{
				id: 'email',
				label: __( 'Sent to', 'newspack-plugin' ),
				enableGlobalSearch: true,
				getValue: ( { item } ) => item.email,
				render: ( { item } ) => <span>{ item.email }</span>,
			},
			{
				id: 'status',
				label: __( 'Status', 'newspack-plugin' ),
				getValue: ( { item } ) => item.status,
				render: ( { item } ) =>
					'expired' === item.status ? (
						<StatusIndicator status="ended">{ __( 'Expired', 'newspack-plugin' ) }</StatusIndicator>
					) : (
						<StatusIndicator status="pending">{ __( 'Pending', 'newspack-plugin' ) }</StatusIndicator>
					),
				enableSorting: false,
			},
			{
				id: 'sentAt',
				label: __( 'Sent', 'newspack-plugin' ),
				getValue: ( { item } ) => item.sentAt || '',
				render: ( { item } ) => <span className="newspack-dataviews__date">{ item.sentAt ? fmtDate( item.sentAt ) : '—' }</span>,
				enableSorting: true,
			},
		],
		[]
	);

	const inviteActions = useMemo< Action< GroupInvite >[] >(
		() => [
			{
				id: 'resend-invite',
				label: __( 'Resend invite', 'newspack-plugin' ),
				// Re-issuing an invitation is a new invitation, so it needs an active
				// group — the same gate the endpoint applies.
				isEligible: () => isActive( group ),
				supportsBulk: true,
				callback: items => setModal( { kind: 'resend-invite', invites: items } ),
			},
			{
				id: 'cancel-invite',
				label: __( 'Cancel invite', 'newspack-plugin' ),
				isDestructive: true,
				// Cancelling is a write like any other, so it needs the caller's write
				// capability. Unlike resending it does not need an active group —
				// clearing invitations off a lapsed group is exactly when it is useful.
				isEligible: () => isManageable( group ),
				supportsBulk: true,
				callback: items => setModal( { kind: 'cancel-invite', invites: items } ),
			},
		],
		[ group ]
	);

	const { data: processedInvites, paginationInfo: invitesPagination } = useMemo(
		() => filterSortAndPaginate( inviteRows, invitesView, inviteFields ),
		[ inviteRows, invitesView, inviteFields ]
	);

	// Only loading a group replaces the screen. A reload of the same group after a write
	// keeps it, and any open modal, mounted, so a flow that refreshes while staying open
	// keeps what it is showing.
	if ( loading && Number( group?.id ) !== Number( id ) ) {
		return (
			<div className="newspack-subscribers__loading">
				<Waiting isCenter />
			</div>
		);
	}

	if ( error || ! group ) {
		return (
			<Notice
				isError
				/* translators: %s: singular group label (e.g. "Group", "Team"). */
				noticeText={ error || sprintf( __( '%s not found.', 'newspack-plugin' ), GROUP_LABEL ) }
			>
				<Button variant="link" onClick={ reload }>
					{ __( 'Retry', 'newspack-plugin' ) }
				</Button>
			</Notice>
		);
	}

	const hasSeats = seatsRemaining( group ) > 0;
	const canInvite = isActive( group ) && hasSeats;
	const hasLink = !! group.inviteLink?.active;
	const invitesNote = pendingInvitesText( group );

	const copyInviteLink = async () => {
		let url = '';
		try {
			// An existing link is copied as-is; if there is none, creating it is
			// implicit in the first copy, mirroring the owner's My Account flow.
			url = ( hasLink ? group.inviteLink?.url : ( await actions.generateInviteLink() )?.url ) || '';
		} catch ( e ) {
			setSnackbar( { message: ( e as ApiError )?.message || __( 'Could not create the invite link.', 'newspack-plugin' ) } );
			return;
		}
		if ( ! url ) {
			setSnackbar( { message: __( 'Could not create the invite link.', 'newspack-plugin' ) } );
			return;
		}
		// `clipboard` is absent in an insecure context and in older browsers, where
		// optional chaining would resolve to undefined and let the await succeed —
		// reporting a copy that never happened. The link is minted either way, so a
		// clipboard failure reports the link, not a failed action.
		let copied = false;
		try {
			if ( window.navigator?.clipboard?.writeText ) {
				await window.navigator.clipboard.writeText( url );
				copied = true;
			}
		} catch ( e ) {
			copied = false;
		}
		onDone(
			copied
				? __( 'Invite link copied to clipboard.', 'newspack-plugin' )
				: __( 'Invite link ready, but it could not be copied to your clipboard.', 'newspack-plugin' )
		);
	};

	return (
		<Stack direction="column" gap="xl" className="newspack-subscribers__profile">
			{ roleError && <Notice isError noticeText={ roleError } /> }
			<TableCard
				heading={ 2 }
				title={
					<>
						{ __( 'Members', 'newspack-plugin' ) }{ ' ' }
						<span className="newspack-subscribers__seat-count">{ `(${ seatUsageText( group ) })` }</span>
					</>
				}
				description={ invitesNote && <span className="newspack-subscribers__muted">{ invitesNote }</span> }
				actions={
					<>
						{ /* Only offered while no payment method renews the group: the owner holds billing. */ }
						{ group.ownerChangeable && (
							<Button
								variant="tertiary"
								size="compact"
								onClick={ () => setModal( { kind: 'owner' } ) }
								disabled={ ! isManageable( group ) }
							>
								{ __( 'Change owner', 'newspack-plugin' ) }
							</Button>
						) }
						<Button
							variant="tertiary"
							size="compact"
							onClick={ () => setModal( { kind: 'seats' } ) }
							disabled={ ! isManageable( group ) }
						>
							{ __( 'Adjust seats', 'newspack-plugin' ) }
						</Button>
						<Dropdown
							placement="bottom-end"
							renderToggle={ ( { isOpen, onToggle } ) => (
								<Button
									variant="tertiary"
									size="compact"
									onClick={ onToggle }
									aria-expanded={ isOpen }
									disabled={ ! isActive( group ) }
								>
									{ __( 'Add members', 'newspack-plugin' ) }
								</Button>
							) }
							renderContent={ ( { onClose } ) => (
								<MenuGroup>
									<MenuItem
										disabled={ ! canInvite }
										onClick={ () => {
											onClose();
											setModal( { kind: 'add-members' } );
										} }
									>
										{ __( 'Add directly', 'newspack-plugin' ) }
									</MenuItem>
									<MenuItem
										disabled={ ! canInvite }
										onClick={ () => {
											onClose();
											setModal( { kind: 'invite' } );
										} }
									>
										{ __( 'Invite by email', 'newspack-plugin' ) }
									</MenuItem>
									<MenuItem
										onClick={ () => {
											onClose();
											copyInviteLink();
										} }
									>
										{ hasLink ? __( 'Copy invite link', 'newspack-plugin' ) : __( 'Create invite link', 'newspack-plugin' ) }
									</MenuItem>
									{ hasLink && (
										<MenuItem
											onClick={ () => {
												onClose();
												setModal( { kind: 'regenerate-link' } );
											} }
										>
											{ __( 'Regenerate invite link', 'newspack-plugin' ) }
										</MenuItem>
									) }
									{ hasLink && (
										<MenuItem
											isDestructive
											onClick={ () => {
												onClose();
												setModal( { kind: 'disable-link' } );
											} }
										>
											{ __( 'Disable invite link', 'newspack-plugin' ) }
										</MenuItem>
									) }
								</MenuGroup>
							) }
						/>
					</>
				}
			>
				<DataViews
					countLabel={ ( count, formatted ) =>
						sprintf(
							/* translators: %s: number of members in the group. */
							_n( '%s member', '%s members', count, 'newspack-plugin' ),
							formatted
						)
					}
					className={
						isSearchable
							? 'newspack-subscribers__members-dataviews'
							: 'newspack-subscribers__members-dataviews newspack-subscribers__no-toolbar'
					}
					data={ processedMembers }
					fields={ memberFields }
					view={ shownMembersView }
					onChangeView={ setMembersView }
					actions={ memberActions }
					paginationInfo={ membersPagination }
					defaultLayouts={ { table: {} } }
					getItemId={ item => String( item.id ) }
					onClickItem={ openMember }
					isItemClickable={ item => !! item.id }
					search={ isSearchable }
					inlineFilters
					viewOptions={ false }
				/>
			</TableCard>

			{ inviteRows.length > 0 && (
				<TableCard heading={ 2 } title={ __( 'Invitations', 'newspack-plugin' ) }>
					<DataViews
						countLabel={ ( count, formatted ) =>
							sprintf(
								/* translators: %s: number of invitations sent for the group. */
								_n( '%s invitation', '%s invitations', count, 'newspack-plugin' ),
								formatted
							)
						}
						className="newspack-subscribers__no-toolbar"
						data={ processedInvites }
						fitColumns={ FIT_COLUMNS }
						fields={ inviteFields }
						view={ invitesView }
						onChangeView={ setInvitesView }
						actions={ inviteActions }
						paginationInfo={ invitesPagination }
						defaultLayouts={ { table: {} } }
						getItemId={ item => item.id as string }
						search={ false }
						viewOptions={ false }
					/>
				</TableCard>
			) }

			{ 'add-members' === modal?.kind && <AddMembersFlow group={ group } actions={ actions } onClose={ closeModal } onDone={ onDone } /> }
			{ 'invite' === modal?.kind && <InviteMemberFlow group={ group } actions={ actions } onClose={ closeModal } onDone={ onDone } /> }
			{ 'remove' === modal?.kind && (
				<RemoveMemberFlow members={ modal.members as GroupMember[] } actions={ actions } onClose={ closeModal } onDone={ onDone } />
			) }
			{ 'remove-owner-seat' === modal?.kind && (
				<RemoveOwnerSeatFlow owner={ modal.members?.[ 0 ] } actions={ actions } onClose={ closeModal } onDone={ onDone } />
			) }
			{ 'owner' === modal?.kind && <ChangeOwnerFlow group={ group } actions={ actions } onClose={ closeModal } onDone={ onDone } /> }
			{ 'seats' === modal?.kind && <AdjustSeatsFlow group={ group } actions={ actions } onClose={ closeModal } onDone={ onDone } /> }
			{ 'regenerate-link' === modal?.kind && <RegenerateLinkFlow actions={ actions } onClose={ closeModal } onDone={ onDone } /> }
			{ 'disable-link' === modal?.kind && <DisableLinkFlow actions={ actions } onClose={ closeModal } onDone={ onDone } /> }
			{ 'resend-invite' === modal?.kind && (
				<ResendInviteFlow invites={ modal.invites as GroupInvite[] } actions={ actions } onClose={ closeModal } onDone={ onDone } />
			) }
			{ 'cancel-invite' === modal?.kind && (
				<CancelInviteFlow invites={ modal.invites as GroupInvite[] } actions={ actions } onClose={ closeModal } onDone={ onDone } />
			) }
			{ 'view-subscription' === modal?.kind && <SubscriptionDetailsDrawer group={ group } onViewOwner={ goToOwner } onClose={ closeModal } /> }

			{ snackbar && (
				<div className="newspack-subscribers__snackbar">
					<Snackbar onRemove={ () => setSnackbar( null ) }>{ snackbar.message }</Snackbar>
				</div>
			) }
		</Stack>
	);
}

// Remount on id change (key) so per-id state — modal, snackbar, table views —
// resets cleanly rather than briefly showing the previous group's state.
export default function GroupDetail() {
	const { id } = useParams< { id: string } >();
	return <GroupDetailView key={ id } />;
}
