/**
 * WordPress dependencies
 */
import { createContext, useContext } from '@wordpress/element';

/**
 * Internal dependencies
 */
import type { LoopPostLabels } from './labels';

type LoopPostData = LoopPostLabels;

export type LoopPost = { id: number; type: string; post?: LoopPostData };

export const LoopPostsContext = createContext< LoopPost[] >( [] );

export const useLoopPost = ( postId?: number ): LoopPostData | undefined =>
	useContext( LoopPostsContext ).find( loopPost => loopPost.id === postId )?.post;
