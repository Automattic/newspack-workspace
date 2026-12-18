/**
 * WordPress dependencies
 */
import { createContext, useContext } from '@wordpress/element';

/**
 * Internal dependencies
 */
import type { LoopPostLabels } from './labels';

export type LoopPost = { id: number; type: string; post?: LoopPostLabels };

export const LoopPostsContext = createContext< LoopPost[] >( [] );

export const useLoopPost = ( postId?: number ): LoopPostLabels | undefined =>
	useContext( LoopPostsContext ).find( loopPost => loopPost.id === postId )?.post;
