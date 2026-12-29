/**
 * A label block whose post has nothing to show. It prints nothing on the front
 * end, so in the editor it prints nothing either until it's selected. Hiding it
 * with CSS would keep it in the DOM, where it is still a first child and moves
 * the block gap onto the next block.
 */
export const EmptyLabel = ( { blockProps, isSelected, note }: { blockProps: Record< string, unknown >; isSelected: boolean; note: string } ) =>
	isSelected ? <div { ...blockProps }>{ note }</div> : null;
