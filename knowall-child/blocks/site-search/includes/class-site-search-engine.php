<?php
/**
* Site_Search_Engine
*
* Searches every public post type plus public taxonomy terms.
*
* Why this runs its own query rather than reusing WordPress search:
* the Heroic KB plugin filters pre_get_posts in several places
* (HT_Knowledge_Base::ht_kb_pre_get_posts_filter, and
* HT_Knowledge_Base_Restrict_Access::hkb_restrict_search among them) to narrow
* results to knowledge base articles. A site wide search built on the main query
* would be fighting those filters on every request. A dedicated WP_Query, run
* outside the main query, is not touched by them.
*
* Access control is applied deliberately rather than inherited: search is the
* easiest place to leak content, since a restricted post's title and excerpt are
* exactly what a result row shows.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'Site_Search_Engine' ) ){

	class Site_Search_Engine {

		//how many results per content group before "view all"
		const PER_GROUP = 5;

		//upper bound on any single query, so a short term cannot scan the table
		const MAX_ROWS = 60;

		//shortest term worth querying
		const MIN_LENGTH = 2;

		/**
		* Post types this block searches.
		*
		* Public types only, minus attachments - a media item's title is rarely
		* what a visitor is looking for, and its "content" is a file path.
		*
		* @return (Array) Post type names
		*/
		public static function get_post_types(){
			$types = get_post_types( array( 'public' => true, 'exclude_from_search' => false ), 'names' );

			unset( $types['attachment'] );

			/**
			* The AI training log is a public type but is internal bookkeeping,
			* so it never belongs in visitor facing results.
			*/
			unset( $types['ht_ai_search_training_log'] );

			return apply_filters( 'site_search_post_types', array_values( $types ) );
		}

		/**
		* Taxonomies whose terms can appear as results.
		* @return (Array) Taxonomy names
		*/
		public static function get_taxonomies(){
			$taxonomies = get_taxonomies( array( 'public' => true ), 'names' );

			//formats are not a browsable concept for visitors
			unset( $taxonomies['post_format'] );
			unset( $taxonomies['ht_ai_search_training_run_id'] );

			return apply_filters( 'site_search_taxonomies', array_values( $taxonomies ) );
		}

		/**
		* Human label for a post type, used as a group heading.
		* @param (String) $type Post type name
		* @return (String) Label
		*/
		public static function get_type_label( $type ){
			$object = get_post_type_object( $type );

			if( $object && !empty( $object->labels->name ) ){
				return $object->labels->name;
			}

			return ucfirst( str_replace( array( '_', '-' ), ' ', $type ) );
		}

		/**
		* Run a search.
		*
		* @param (String) $term The search term
		* @param (Array) $args Optional: post_type to restrict to, per_group,
		*                      include_terms
		* @return (Array) { groups, terms, total, query }
		*/
		public static function search( $term, array $args = array() ){
			$term = trim( wp_strip_all_tags( (string) $term ) );

			$empty = array(
				'groups' => array(),
				'terms'  => array(),
				'total'  => 0,
				'query'  => $term,
			);

			if( mb_strlen( $term ) < self::MIN_LENGTH ){
				return $empty;
			}

			$defaults = array(
				'post_type'     => '',
				'per_group'     => self::PER_GROUP,
				'include_terms' => true,
			);

			$args = wp_parse_args( $args, $defaults );

			$per_group = max( 1, min( 20, absint( $args['per_group'] ) ) );

			//a single requested type, when it is one we actually search
			$types = self::get_post_types();

			if( !empty( $args['post_type'] ) && in_array( $args['post_type'], $types, true ) ){
				$types = array( $args['post_type'] );
			}

			$posts = self::query_posts( $term, $types, $per_group );

			$found_terms = ( $args['include_terms'] && empty( $args['post_type'] ) )
				? self::query_terms( $term, $per_group )
				: array();

			$total = 0;

			foreach( $posts as $group ){
				$total += count( $group['items'] );
			}

			$total += count( $found_terms );

			return array(
				'groups' => array_values( $posts ),
				'terms'  => $found_terms,
				'total'  => $total,
				'query'  => $term,
			);
		}

		/**
		* Query posts across the given types, grouped by type.
		*
		* One query for all types rather than one per type: WordPress can search
		* several post types in a single pass, and grouping afterwards costs
		* nothing compared with N queries.
		*
		* @param (String) $term The search term
		* @param (Array) $types Post types
		* @param (Int) $per_group Max results per type
		* @return (Array) type => { type, label, items }
		*/
		private static function query_posts( $term, array $types, $per_group ){
			if( empty( $types ) ){
				return array();
			}

			$query = new WP_Query( array(
				'post_type'              => $types,
				'post_status'            => 'publish',
				's'                      => $term,
				'posts_per_page'         => self::MAX_ROWS,
				'ignore_sticky_posts'    => true,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				//search relevance, then recency
				'orderby'                => array( 'relevance' => 'DESC', 'date' => 'DESC' ),
				/**
				* Marks this query so the KB plugin's search filters can be told
				* apart from ours if a site needs to special case it.
				*/
				'site_search'            => true,
			) );

			$groups = array();

			foreach( $query->posts as $post ){
				//access control - a restricted post must not surface here
				if( !self::user_can_read( $post ) ){
					continue;
				}

				$type = $post->post_type;

				if( !isset( $groups[ $type ] ) ){
					$groups[ $type ] = array(
						'type'  => $type,
						'label' => self::get_type_label( $type ),
						'items' => array(),
					);
				}

				//already full for this type
				if( count( $groups[ $type ]['items'] ) >= $per_group ){
					continue;
				}

				$groups[ $type ]['items'][] = array(
					'id'      => $post->ID,
					'title'   => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
					'url'     => get_permalink( $post ),
					'excerpt' => self::get_excerpt( $post, $term ),
					'type'    => $type,
				);
			}

			wp_reset_postdata();

			/**
			* Return groups in the order get_post_types() lists them, so the
			* result panel does not reshuffle between searches.
			*/
			$ordered = array();

			foreach( $types as $type ){
				if( isset( $groups[ $type ] ) && !empty( $groups[ $type ]['items'] ) ){
					$ordered[ $type ] = $groups[ $type ];
				}
			}

			return $ordered;
		}

		/**
		* Find taxonomy terms whose name or description matches.
		*
		* @param (String) $term The search term
		* @param (Int) $limit Max terms
		* @return (Array) Term result rows
		*/
		private static function query_terms( $term, $limit ){
			$taxonomies = self::get_taxonomies();

			if( empty( $taxonomies ) ){
				return array();
			}

			/**
			* Two queries, because get_terms cannot do this in one.
			*
			* Its `search` argument matches the term NAME and slug only - a
			* category whose description mentions the term is not returned.
			* `description__like` covers the description but ignores the name.
			* There is no OR between them within a single get_terms call, so both
			* run and the results are merged.
			*/
			$by_name = get_terms( array(
				'taxonomy'   => $taxonomies,
				'search'     => $term,
				'number'     => self::MAX_ROWS,
				'hide_empty' => false,
			) );

			$by_description = get_terms( array(
				'taxonomy'          => $taxonomies,
				'description__like' => $term,
				'number'            => self::MAX_ROWS,
				'hide_empty'        => false,
			) );

			$by_name        = is_wp_error( $by_name ) ? array() : $by_name;
			$by_description = is_wp_error( $by_description ) ? array() : $by_description;

			/**
			* Name matches first - a category actually called "training" is a
			* better answer than one that merely mentions it - then deduplicate
			* by term id so a term matching both ways appears once.
			*/
			$found = array();

			foreach( array_merge( $by_name, $by_description ) as $t ){
				if( !isset( $found[ $t->term_id ] ) ){
					$found[ $t->term_id ] = $t;
				}
			}

			$found = array_values( $found );

			if( empty( $found ) ){
				return array();
			}

			$out = array();

			foreach( $found as $t ){
				if( count( $out ) >= $limit ){
					break;
				}

				//a restricted release category must not be advertised
				if( !self::term_is_visible( $t ) ){
					continue;
				}

				$link = get_term_link( $t );

				if( is_wp_error( $link ) ){
					continue;
				}

				$taxonomy = get_taxonomy( $t->taxonomy );

				/**
				* When the match came from the description rather than the name,
				* show a snippet of it - otherwise a row like "ActivityChannel"
				* for a search of "printing" looks like a mistake.
				*/
				$excerpt = '';

				if( false === mb_stripos( $t->name, $term ) && '' !== trim( (string) $t->description ) ){
					$excerpt = self::snippet( $t->description, $term );
				}

				$out[] = array(
					'id'       => $t->term_id,
					'title'    => html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' ),
					'url'      => $link,
					'excerpt'  => $excerpt,
					'taxonomy' => $t->taxonomy,
					'label'    => ( $taxonomy && !empty( $taxonomy->labels->singular_name ) )
						? $taxonomy->labels->singular_name
						: $t->taxonomy,
					'count'    => (int) $t->count,
				);
			}

			return $out;
		}

		/**
		* Whether the current user may see a post in results.
		*
		* Search is where restricted content leaks most easily, since a result row
		* shows exactly the title and excerpt the restriction is meant to hide.
		* Both the per post role rules and the release category access rules are
		* applied here.
		*
		* @param (Object) $post The post
		* @return (Bool) True when the post may be listed
		*/
		private static function user_can_read( $post ){
			//password protected posts reveal nothing useful in a result row
			if( !empty( $post->post_password ) ){
				return false;
			}

			//per post role visibility, from the SSO content authorization module
			if( class_exists( 'SSO_Content_Access' ) && !SSO_Content_Access::user_can_view( $post->ID ) ){
				return false;
			}

			/**
			* A release in a restricted category must not appear either - the
			* category rule is separate from the per post one.
			*/
			if( 'ht_kb' === $post->post_type && class_exists( 'Release_Card_Helpers' ) ){
				$terms = get_the_terms( $post->ID, 'release_category' );

				if( !empty( $terms ) && !is_wp_error( $terms ) ){
					$visible = false;

					foreach( $terms as $t ){
						if( Release_Card_Helpers::is_category_visible_to_current_user( array( 'term_id' => $t->term_id ) ) ){
							$visible = true;
							break;
						}
					}

					if( !$visible ){
						return false;
					}
				}
			}

			return (bool) apply_filters( 'site_search_user_can_read', true, $post );
		}

		/**
		* Whether a term may be listed.
		* @param (Object) $term The term
		* @return (Bool) True when visible
		*/
		private static function term_is_visible( $term ){
			if( 'release_category' === $term->taxonomy && class_exists( 'Release_Card_Helpers' ) ){
				return Release_Card_Helpers::is_category_visible_to_current_user( array( 'term_id' => $term->term_id ) );
			}

			return (bool) apply_filters( 'site_search_term_is_visible', true, $term );
		}

		/**
		* A short excerpt for a result row, preferring text around the match.
		*
		* @param (Object) $post The post
		* @param (String) $term The search term
		* @return (String) Plain text excerpt
		*/
		private static function get_excerpt( $post, $term ){
			$text = has_excerpt( $post ) ? $post->post_excerpt : $post->post_content;

			//strip blocks and shortcodes before measuring, or the excerpt is markup
			$text = excerpt_remove_blocks( $text );
			$text = strip_shortcodes( $text );

			return self::snippet( $text, $term );
		}

		/**
		* Reduce text to a short plain snippet, windowed around the search term.
		*
		* Shared by post excerpts and taxonomy descriptions, so a term matched on
		* its description shows the matching sentence rather than always the
		* opening one.
		*
		* @param (String) $text The source text
		* @param (String) $term The search term
		* @return (String) Plain text snippet
		*/
		private static function snippet( $text, $term ){
			$text = wp_strip_all_tags( (string) $text );
			$text = preg_replace( '/\s+/u', ' ', $text );
			$text = trim( $text );

			if( '' === $text ){
				return '';
			}

			$length = 140;

			/**
			* Window around the first match, so the row shows why it matched.
			* Only shifted when the match is far enough in that the opening text
			* would not already contain it.
			*/
			$position = mb_stripos( $text, $term );

			if( false !== $position && $position > 40 ){
				$start = max( 0, $position - 40 );
				$text  = '…' . trim( mb_substr( $text, $start, $length ) );
			} else {
				$text = mb_substr( $text, 0, $length );
			}

			if( mb_strlen( $text ) >= $length ){
				$text .= '…';
			}

			return $text;
		}

		/**
		* The URL of the full results page for a term.
		* @param (String) $term The search term
		* @param (String) $post_type Optional type filter
		* @return (String) URL
		*/
		public static function get_results_url( $term, $post_type = '' ){
			$url = add_query_arg( 's', rawurlencode( $term ), home_url( '/' ) );

			if( !empty( $post_type ) ){
				$url = add_query_arg( 'post_type', sanitize_key( $post_type ), $url );
			}

			return $url;
		}

	}
}
