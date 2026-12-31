# CellList

A list of items inside a table cell, one per line: the first two, then "Show N more" / "Show less" for the rest. The count tells the reader how much is hidden before they open it. When only one item would be hidden, it shows inline and there is no toggle, because "Show 1 more" saves nothing.

```jsx
import { CellList } from 'newspack-components';
```

Use it for every cell that lists several named things, such as plans, gates or rules, except the title column (see the [DataViews README](../dataviews/README.md)). Show each item as plain text, or as a link when it has its own screen. Don't put the items in badges: a badge marks a state, such as Active or Failed (see the [StatusIndicator README](../status-indicator/README.md)).

```jsx
<CellList>
	{ item.unlocks.map( gate => (
		<a key={ gate.id } href={ gateEditUrl( gate.id ) }>
			{ gate.title }
		</a>
	) ) }
</CellList>
```

## Props

- `children`: the items, one per line. Each needs a `key`.
- `limit`: how many items show before "Show N more". Defaults to `2`. A list one item over the limit shows every item.
- `defaultExpanded`: whether the list starts open.
- `onToggle`: called with the new state when the list opens or closes.
- `showMoreLabel`: called with the number of hidden items, and returns the closed toggle's text in place of "Show N more".
- `showLessLabel`: the open toggle's text, in place of "Show less".

DataViews remounts its cells when the fields are rebuilt, which closes an open list. When a list has to stay open across that, keep the open rows outside the cell and pass them back through `defaultExpanded` and `onToggle`.

## Outside newspack-plugin

"Show N more" and "Show less" are in the `newspack-plugin` text domain. A plugin with its own text domain never loads those translations, so the two read in English there. Pass both labels in the plugin's own text domain:

```jsx
<CellList
	showMoreLabel={ count =>
		sprintf(
			// translators: %d: the number of items the toggle reveals.
			_n( 'Show %d more', 'Show %d more', count, 'my-plugin' ),
			count
		)
	}
	showLessLabel={ __( 'Show less', 'my-plugin' ) }
>
	{ items }
</CellList>
```
