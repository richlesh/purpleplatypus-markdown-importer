<?php
/**
 * Finds the WordPress user named by the `author` front matter.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD;

final class Author {

	/**
	 * Look the author up by login, then by email address, then by display name.
	 * The post's author stays as it is when no single user matches, the user cannot write this
	 * type of post, or the current user may not give posts to other people.
	 *
	 * @param string $value     The author as written in the front matter.
	 * @param string $post_type post or page.
	 * @return array{id:int,name:string,note:string} ID 0 and a note for the user when nothing was found.
	 */
	public static function resolve( string $value, string $post_type = 'post' ): array {
		$value = trim( $value );
		$user  = null;
		$many  = false;
		if ( '' !== $value ) {
			$user = get_user_by( 'login', $value );
			if ( ! $user && is_email( $value ) ) {
				$user = get_user_by( 'email', $value );
			}
			if ( ! $user ) {
				$hits = get_users(
					array(
						'search'         => $value,
						'search_columns' => array( 'display_name' ),
						'number'         => 2,
					)
				);
				// Display names are not unique, and the search is not case-sensitive.
				$hits = array_values( array_filter( $hits, static fn( $u ) => 0 === strcasecmp( $u->display_name, $value ) ) );
				$many = count( $hits ) > 1;
				$user = 1 === count( $hits ) ? $hits[0] : null;
			}
		}

		$fail = static fn( string $note ): array => array(
			'id'   => 0,
			'name' => '',
			'note' => $note,
		);
		if ( ! $user ) {
			return $fail(
				$many
					/* translators: %s: author as written in the front matter */
					? sprintf( __( 'Author "%s" matches more than one user and was not set.', 'purpleplatypus-markdown-importer' ), $value )
					/* translators: %s: author as written in the front matter */
					: sprintf( __( 'Author "%s" does not match any user and was not set.', 'purpleplatypus-markdown-importer' ), $value )
			);
		}
		$obj = get_post_type_object( $post_type );
		if ( ! $obj || ! user_can( $user, $obj->cap->edit_posts ) ) {
			/* translators: %s: user name */
			return $fail( sprintf( __( '%s may not write this type of post, so the author was not set.', 'purpleplatypus-markdown-importer' ), $user->display_name ) );
		}
		if ( get_current_user_id() !== $user->ID && ! current_user_can( 'edit_others_posts' ) ) {
			return $fail( __( 'You are not allowed to give posts to other authors, so the author was not set.', 'purpleplatypus-markdown-importer' ) );
		}
		return array(
			'id'   => (int) $user->ID,
			'name' => $user->display_name,
			'note' => '',
		);
	}
}
