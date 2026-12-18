/**
 * WordPress dependencies
 */
import { createContext } from '@wordpress/element';

export type LoopPost = { id: number; type: string };

export const LoopPostsContext = createContext< LoopPost[] >( [] );
