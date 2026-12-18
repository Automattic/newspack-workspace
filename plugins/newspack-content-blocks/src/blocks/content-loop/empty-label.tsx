/**
 * A label block whose post has nothing to show. It prints nothing on the front
 * end, so in the editor it takes no room either until it's selected.
 */
export const EmptyLabel = ( {
	blockProps,
	isSelected,
	note,
}: {
	blockProps: Record< string, unknown > & { style?: Record< string, unknown > };
	isSelected: boolean;
	note: string;
} ) => (
	<div { ...blockProps } style={ isSelected ? blockProps.style : { ...blockProps.style, display: 'none' } }>
		{ isSelected && note }
	</div>
);
