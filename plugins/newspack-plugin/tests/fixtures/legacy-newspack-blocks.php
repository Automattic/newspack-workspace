<?php
/**
 * The parts of newspack-blocks 4.38.0's main file that can clash with the bundled copy.
 *
 * That plugin is retired and 4.38.0 is its last release, but sites can still have it
 * installed. Its early return and its function names can't change any more, so if a test
 * that includes this file fails, fix the bundled copy and leave this file as it is.
 *
 * @package Newspack\Tests
 */

if ( class_exists( 'Newspack\Bundled_Blocks', false ) && Newspack\Bundled_Blocks::is_loaded() ) {
	return;
}

throw new RuntimeException( 'newspack-blocks did not stop for the bundled copy, so it would declare the same classes again.' );

// PHP declares these when it compiles the file, before the early return runs.
function newspack_articles_block_register_rest_routes() {}
function newspack_authors_block_register_rest_routes() {}
function newspack_author_list_block_register_rest_routes() {}
function newspack_iframe_block_register_rest_routes() {}
function newspack_blocks_plugin_textdomain() {}
