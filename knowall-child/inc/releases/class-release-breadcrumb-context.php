<?php
/**
* Makes the knowledge base breadcrumb follow the section the reader came from.
*
* An article now belongs to two vocabularies at once: ht_kb_category places it in
* the features section, release_category places it in a release. The plugin's
* breadcrumb only knows about ht_kb_category, so an article opened from a release
* still showed the features trail:
*
*   Home > Features > EverydayLogin > NavigateUserDashboard
*
* when the reader expected the release they had just been browsing:
*
*   Home > Releases > Release to prod-1 21-Jul-26 > NavigateUserDashboard
*
* The plugin exposes an ht_kb_get_ancestors filter, so the trail is rewritten
* through that rather than by editing the plugin - which means a plugin update
* cannot undo this.
*
* Which section the reader is in is decided from the referring URL, falling back to
* the article's own terms. See resolve_release_term() for why.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'Release_Breadcrumb_Context' ) ){

	class Release_Breadcrumb_Context {

		//the original section taxonomy, kept as the default
		const TAXONOMY = 'release_category';

		/**
		* Query arg that pins the trail to a release.
		*
		* The referrer is not always available - it is stripped by some privacy
		* settings, lost on a hard refresh, and absent when a link is opened in a new
		* tab. A link carrying ?release=slug survives all of those.
		*/
		const QUERY_ARG = 'release';

		//the knowledge base's own category taxonomy, and the query arg that pins it
		const FEATURES_TAXONOMY  = 'ht_kb_category';
		const FEATURES_QUERY_ARG = 'feature';

		/**
		* Every section an article can be read in, in priority order.
		*
		* An article may belong to a release AND a workflow AND a feature area at the
		* same time, so the trail is decided by where the reader came from rather than
		* by the article's own terms. Each entry names the taxonomy and the query
		* argument that pins the trail to it.
		*
		* @return (Array) taxonomy => query arg
		*/
		public static function sections(){
			$sections = array(
				self::TAXONOMY => self::QUERY_ARG,
			);

			if( class_exists( 'Workflow_Taxonomy' ) ){
				$sections[ Workflow_Taxonomy::TAXONOMY ] = 'workflow';
			}

			/**
			* The Features section - the knowledge base's own category taxonomy.
			*
			* Listed so that an article in several feature categories can be pinned to
			* the one the reader browsed from, exactly as it can for a release or a
			* workflow. It has no landing page of its own here: the breadcrumb block's
			* own "Features" label stays, see find_releases_page().
			*/
			$sections[ self::FEATURES_TAXONOMY ] = self::FEATURES_QUERY_ARG;

			//only registered taxonomies, so an early call cannot warn
			foreach( array_keys( $sections ) as $taxonomy ){
				if( !taxonomy_exists( $taxonomy ) ){
					unset( $sections[ $taxonomy ] );
				}
			}

			return apply_filters( 'release_breadcrumb_sections', $sections );
		}

		//Constructor
		function __construct(){
			add_filter( 'ht_kb_get_ancestors', array( $this, 'filter_ancestors' ), 20 );

			/**
			* The breadcrumb block prepends its own archive crumb - "Features" - from
			* its kb_archive_text attribute, and it does that AFTER
			* ht_kb_get_ancestors() has returned. So the filter above cannot reach it,
			* and an article opened from a release read:
			*
			*   Home > Features > Release to prod-1 > NavigateUserDashboard
			*
			* with the release category correct but the section above it wrong.
			*
			* render_block_data runs just before the block renders, which is late
			* enough to rewrite that attribute for this one request. The saved block
			* is untouched - only what this page render sees changes.
			*/
			add_filter( 'render_block_data', array( $this, 'filter_breadcrumb_block' ), 10, 1 );

			/**
			* Article links inside a release category listing carry the release slug,
			* so the trail is still correct when the referrer is missing.
			*/
			add_filter( 'post_type_link', array( $this, 'add_release_context_to_link' ), 20, 2 );
			add_filter( 'post_link', array( $this, 'add_release_context_to_link' ), 20, 2 );
		}

		/**
		* Point the breadcrumb block's archive crumb at Releases.
		*
		* Only for the knowledge base breadcrumb, only on a single article, and only
		* when that article is being read in a release context - every other render
		* is passed through untouched.
		*
		* @param (Array) $block The parsed block
		* @return (Array) The block, with the archive label and link possibly changed
		*/
		function filter_breadcrumb_block( $block ){
			if( empty( $block['blockName'] ) || 'heroickb/category-breadcrumb' !== $block['blockName'] ){
				return $block;
			}

			/**
			* Two cases need the archive crumb relabelled:
			*
			*   a section term archive  - the crumb above the term itself
			*   a single article        - read in a section, see resolve_release_term()
			*
			* The archive case was originally missed, so /workflow-category/<slug>/
			* rendered "Home > Features > Onboarding a Client": the term was right, but
			* the section above it came from the block's own default label.
			*/
			$term = $this->resolve_current_section_term();

			if( !$term ){
				return $block;
			}

			//the page for THIS section, so a workflow article does not say "Releases"
			$page_id = (int) apply_filters(
				'release_breadcrumb_archive_page_id',
				$this->find_releases_page( $term->taxonomy ),
				$term
			);
			$page    = $page_id ? get_post( $page_id ) : null;

			if( !$page || 'publish' !== $page->post_status ){
				return $block;
			}

			if( !isset( $block['attrs'] ) || !is_array( $block['attrs'] ) ){
				$block['attrs'] = array();
			}

			/**
			* Both spellings are set: the block reads kb_archive_text at render time,
			* but the saved markup uses the camelCase kbArchiveText, and which one is
			* present depends on how the block was inserted.
			*/
			$block['attrs']['kbArchiveText']  = get_the_title( $page );
			$block['attrs']['kb_archive_text'] = get_the_title( $page );

			return $block;
		}

		/**
		* The section term this request belongs to, whichever kind of page it is.
		*
		* On a section term archive the answer is simply the queried term. On a single
		* article it depends on where the reader came from, because the article may sit
		* in several sections at once.
		*
		* @return (Object|Null) A term, or null when this is not a section page
		*/
		private function resolve_current_section_term(){
			//a section term archive - the term is the page
			if( is_tax( array_keys( self::sections() ) ) ){
				$term = get_queried_object();

				return ( $term && !is_wp_error( $term ) && !empty( $term->taxonomy ) ) ? $term : null;
			}

			//a single article - decided by the route the reader took
			if( is_singular( 'ht_kb' ) ){
				return $this->resolve_release_term( get_queried_object_id() );
			}

			return null;
		}

		/**
		* Swap the knowledge base category crumb for the release crumb.
		*
		* @param (Array) $paths Ancestor paths, each an array of crumb arrays
		* @return (Array) The paths, possibly rewritten
		*/
		function filter_ancestors( $paths ){
			if( !is_array( $paths ) || empty( $paths ) ){
				return $paths;
			}

			/**
			* Only a single article needs its crumbs rebuilt.
			*
			* On a section term archive the plugin already emits the correct term - it
			* is the queried object - so there is nothing to swap. That page only needed
			* the archive label above it corrected, which filter_breadcrumb_block()
			* handles.
			*/
			if( !is_singular( 'ht_kb' ) ){
				return $paths;
			}

			$term = $this->resolve_release_term( get_queried_object_id() );

			if( !$term ){
				return $paths;
			}

			/**
			* No archive crumb from here.
			*
			* The block prepends its own, and filter_breadcrumb_block() has already
			* relabelled that one to Releases. Adding a second would render
			* "Releases > Releases".
			*/
			$archive = null;

			foreach( $paths as $index => $crumbs ){
				if( !is_array( $crumbs ) ){
					continue;
				}

				$rebuilt  = array();
				$replaced = false;

				foreach( $crumbs as $crumb ){
					$type = isset( $crumb['type'] ) ? $crumb['type'] : '';

					/**
					* kb_home is the "Knowledge Base" / "Features" crumb and kb_tax is
					* the article's category. Both belong to the features trail, so both
					* are dropped and the release equivalents inserted in their place -
					* once, so an article in several categories does not repeat them.
					*/
					if( 'kb_home' === $type || 'kb_tax' === $type ){
						if( !$replaced ){
							if( $archive ){
								$rebuilt[] = $archive;
							}

							foreach( $this->get_term_crumbs( $term ) as $term_crumb ){
								$rebuilt[] = $term_crumb;
							}

							$replaced = true;
						}

						continue;
					}

					$rebuilt[] = $crumb;
				}

				/**
				* Nothing was replaced when the plugin produced no category crumb at
				* all - an uncategorised article. The release crumbs are inserted
				* before the current page instead, so the trail is still complete.
				*/
				if( !$replaced ){
					$rebuilt = $this->insert_before_current( $crumbs, $archive, $this->get_term_crumbs( $term ) );
				}

				$paths[ $index ] = $rebuilt;
			}

			/**
			* One trail, not one per category.
			*
			* The plugin emits a path for every category the article is filed in, so
			* an article in three feature categories rendered three stacked
			* breadcrumbs. Every path has now been rebuilt around the same chosen
			* term, so they are identical apart from where the plugin's own category
			* sat - keeping the first gives a single trail for the category the reader
			* is actually in.
			*/
			$paths = array_values( $paths );

			return array( $paths[0] );
		}

		/**
		* Insert the release crumbs immediately before the current-page crumb.
		*
		* @param (Array) $crumbs The original crumbs
		* @param (Array|Null) $archive The archive crumb, or null
		* @param (Array) $term_crumbs The release term crumbs
		* @return (Array) Rebuilt crumbs
		*/
		private function insert_before_current( $crumbs, $archive, $term_crumbs ){
			$rebuilt  = array();
			$inserted = false;

			foreach( $crumbs as $crumb ){
				if( !$inserted && isset( $crumb['type'] ) && 'kb_current_page' === $crumb['type'] ){
					if( $archive ){
						$rebuilt[] = $archive;
					}

					foreach( $term_crumbs as $term_crumb ){
						$rebuilt[] = $term_crumb;
					}

					$inserted = true;
				}

				$rebuilt[] = $crumb;
			}

			return $inserted ? $rebuilt : $crumbs;
		}

		/**
		* Which category the breadcrumb should be built around - always exactly one.
		*
		* An article can be filed in several categories, in several sections, and the
		* trail shows a single route. Order of preference:
		*
		*   1. an explicit ?release= / ?workflow= / ?feature= slug, which must be one
		*      of the article's own terms - so a hand-edited URL cannot place the
		*      article in a category it does not belong to
		*   2. the referring URL, when it points at one of the article's categories
		*   3. a default, so a direct visit or a reload still gets one trail: the
		*      Features section first, then the others, and within a section the
		*      deepest category with ties broken on name - see get_default_term()
		*
		* @param (Int) $post_id The article
		* @return (Object|Null) The term, or null when the article has no section terms
		*/
		private function resolve_release_term( $post_id ){
			//asked for by the filter, the block render and the page - decide once
			static $resolved = array();

			if( !array_key_exists( $post_id, $resolved ) ){
				$resolved[ $post_id ] = $this->pick_term( $post_id );
			}

			return $resolved[ $post_id ];
		}

		/**
		* The decision behind resolve_release_term().
		*
		* @param (Int) $post_id The article
		* @return (Object|Null) The term, or null when the article has no section terms
		*/
		private function pick_term( $post_id ){
			$terms = wp_get_post_terms( $post_id, array_keys( self::sections() ) );

			if( is_wp_error( $terms ) || empty( $terms ) ){
				return null;
			}

			/**
			* 1. An explicit query arg - ?release=slug or ?workflow=slug.
			*
			* The slug is matched against the article's own terms in that section's
			* taxonomy, so a hand-edited URL can only ever select between sections the
			* article genuinely belongs to. It cannot invent one.
			*/
			foreach( self::sections() as $taxonomy => $query_arg ){
				if( empty( $_GET[ $query_arg ] ) ){
					continue;
				}

				$slug = sanitize_title( wp_unslash( (string) $_GET[ $query_arg ] ) );

				foreach( $terms as $term ){
					if( $term->taxonomy === $taxonomy && $term->slug === $slug ){
						return $term;
					}
				}
			}

			//2. the referrer
			$referred = $this->get_referring_term( $terms );

			if( $referred ){
				return $referred;
			}

			//3. no context - one sensible default rather than every category at once
			return $this->get_default_term( $terms );
		}

		/**
		* The category to use when the reader's route is unknown.
		*
		* The sections are tried in order - Features, then the rest - so an article
		* that is in both a release and a feature area opened directly still shows
		* the features trail it always did. Inside the chosen section the deepest
		* category wins, so a search engine visit gets the most specific route, and
		* ties break on name so the choice is stable between requests instead of
		* following term order. This is the same rule the Release Breadcrumbs block
		* uses.
		*
		* Filterable, to defer to a real primary-category setting:
		* add_filter( 'release_breadcrumb_default_term', function( $term, $terms ){ ... }, 10, 2 );
		*
		* @param (Array) $terms The article's section terms
		* @return (Object|Null) The chosen term
		*/
		private function get_default_term( $terms ){
			$order = array_values( array_unique( array_merge(
				array( self::FEATURES_TAXONOMY ),
				array_keys( self::sections() )
			) ) );

			$chosen = null;

			foreach( $order as $taxonomy ){
				$best  = null;
				$depth = -1;

				foreach( $terms as $term ){
					if( $term->taxonomy !== $taxonomy ){
						continue;
					}

					$term_depth = count( get_ancestors( $term->term_id, $taxonomy, 'taxonomy' ) );

					if( $term_depth > $depth ){
						$best  = $term;
						$depth = $term_depth;
					} elseif( $term_depth === $depth && $best && strcasecmp( $term->name, $best->name ) < 0 ){
						$best = $term;
					}
				}

				if( $best ){
					$chosen = $best;
					break;
				}
			}

			return apply_filters( 'release_breadcrumb_default_term', $chosen, $terms );
		}

		/**
		* The category the referring URL points at.
		*
		* Same host only, and the slug must be one of the article's own terms - a
		* referrer is attacker controllable, so it selects between the article's
		* existing terms and never introduces a new one.
		*
		* The slug is the last path segment under the taxonomy's own rewrite base,
		* not a substring match: "chat" must not match /category/chat-room/, and a
		* slug shared by two taxonomies must resolve to the one the reader was in.
		*
		* @param (Array) $terms The article's section terms
		* @return (Object|Null) The matching term
		*/
		private function get_referring_term( $terms ){
			if( empty( $_SERVER['HTTP_REFERER'] ) ){
				return null;
			}

			$referer = wp_unslash( (string) $_SERVER['HTTP_REFERER'] );

			$referer_host = strtolower( (string) wp_parse_url( $referer, PHP_URL_HOST ) );
			$home_host    = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

			if( '' === $referer_host || $referer_host !== $home_host ){
				return null;
			}

			$segments = array_values( array_filter( explode( '/', (string) wp_parse_url( $referer, PHP_URL_PATH ) ), 'strlen' ) );

			//a paginated archive ends /page/2 - the term is the segment before it
			$count = count( $segments );

			if( $count >= 2 && 'page' === $segments[ $count - 2 ] && ctype_digit( $segments[ $count - 1 ] ) ){
				$segments = array_slice( $segments, 0, $count - 2 );
			}

			if( empty( $segments ) ){
				return null;
			}

			$slug = end( $segments );

			foreach( $terms as $term ){
				if( $term->slug !== $slug ){
					continue;
				}

				$taxonomy = get_taxonomy( $term->taxonomy );
				$base     = ( $taxonomy && !empty( $taxonomy->rewrite['slug'] ) ) ? $taxonomy->rewrite['slug'] : $term->taxonomy;

				//the reader was on this taxonomy's archive, not another that shares the slug
				if( false !== strpos( '/' . implode( '/', $segments ) . '/', '/' . trim( $base, '/' ) . '/' ) ){
					return $term;
				}
			}

			return null;
		}

		/**
		* The crumbs for a release term and its ancestors.
		*
		* Parents are included so a nested release category reads as a full path
		* rather than jumping straight to the deepest term.
		*
		* @param (Object) $term The release term
		* @return (Array) Crumb arrays, outermost first
		*/
		private function get_term_crumbs( $term ){
			$crumbs = array();

			$ancestors = array_reverse( (array) get_ancestors( $term->term_id, $term->taxonomy ) );

			foreach( $ancestors as $ancestor_id ){
				$ancestor = get_term( $ancestor_id, $term->taxonomy );

				if( !$ancestor || is_wp_error( $ancestor ) ){
					continue;
				}

				$crumbs[] = $this->make_crumb( $ancestor );
			}

			$crumbs[] = $this->make_crumb( $term );

			return $crumbs;
		}

		/**
		* Build one crumb from a term.
		*
		* type is kb_tax so the plugin's own template treats it exactly as it treats a
		* knowledge base category crumb - same markup, same styling, no special case.
		*
		* @param (Object) $term The term
		* @return (Array) A crumb
		*/
		private function make_crumb( $term ){
			$link = get_term_link( $term, $term->taxonomy );

			return array(
				'label' => $term->name,
				'link'  => is_wp_error( $link ) ? '' : $link,
				'title' => sprintf( __( 'View all articles in %s', 'knowall-child' ), $term->name ),
				'type'  => 'kb_tax',
			);
		}

		/**
		* Locate the Releases landing page.
		*
		* Cached in an option because this runs on every article view, and the answer
		* only changes when the page is renamed or deleted.
		*
		* @return (Int) Page ID, or 0
		*/
		private function find_releases_page( $taxonomy = self::TAXONOMY ){
			$map = self::section_pages();

			return isset( $map[ $taxonomy ] ) ? (int) $map[ $taxonomy ] : 0;
		}

		/**
		* The landing page for each section, cached.
		*
		* Each section has a page above its category archives - "Releases", "Common
		* Workflows" - and the breadcrumb's top crumb links there and takes its label
		* from the page title. So renaming the page renames the crumb, with no code
		* change.
		*
		* Cached in an option because this runs on every article view, and the answer
		* only changes when a page is renamed, moved or deleted.
		*
		* @return (Array) taxonomy => page ID
		*/
		/**
		* The page containing a card block configured for a taxonomy.
		*
		* @param (String) $taxonomy The section taxonomy
		* @return (Object|Null) The page, or null
		*/
		private static function find_page_listing( $taxonomy ){
			global $wpdb;

			/**
			* Matched on the block's saved attribute. release_category is the block
			* default and so may be absent from the markup, which is why that case
			* also accepts a card block with no taxonomy attribute at all.
			*/
			$needle = '"taxonomy":"' . $taxonomy . '"';

			$id = $wpdb->get_var( $wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				 WHERE post_type = 'page' AND post_status = 'publish'
				   AND post_content LIKE %s
				 ORDER BY ID ASC LIMIT 1",
				'%' . $wpdb->esc_like( $needle ) . '%'
			) );

			/**
			* release_category is the block's default, so a card block placed before
			* the taxonomy attribute existed carries no attribute at all. Any card
			* block that is not explicitly another section counts as a release one.
			*/
			if( !$id && self::TAXONOMY === $taxonomy ){
				$others = array();

				foreach( array_keys( self::sections() ) as $section ){
					if( $section === $taxonomy ){
						continue;
					}

					$others[] = '"taxonomy":"' . $section . '"';
				}

				$sql    = "SELECT ID FROM {$wpdb->posts}
					WHERE post_type = 'page' AND post_status = 'publish'
					  AND post_content LIKE %s";
				$params = array( '%' . $wpdb->esc_like( 'knowall-child/release-card' ) . '%' );

				foreach( $others as $other ){
					$sql     .= ' AND post_content NOT LIKE %s';
					$params[] = '%' . $wpdb->esc_like( $other ) . '%';
				}

				$sql .= ' ORDER BY ID ASC LIMIT 1';

				$id = $wpdb->get_var( $wpdb->prepare( $sql, $params ) );
			}

			return $id ? get_post( (int) $id ) : null;
		}

		private static function section_pages(){
			$cached = get_option( 'release_breadcrumb_section_pages' );

			if( is_array( $cached ) ){
				//a deleted page invalidates the whole map rather than serving a dead id
				$valid = true;

				foreach( $cached as $page_id ){
					if( $page_id && !get_post( (int) $page_id ) ){
						$valid = false;
						break;
					}
				}

				if( $valid ){
					return $cached;
				}
			}

			/**
			* Slug candidates per section, then the page title as a last resort. The
			* obvious slug is often taken by the taxonomy archive itself, which is why
			* "releases" resolves to a page slugged "releases-article".
			*/
			$candidates = array(
				self::TAXONOMY => array( 'slugs' => array( 'releases', 'releases-article' ), 'title' => 'Releases' ),
			);

			if( class_exists( 'Workflow_Taxonomy' ) ){
				/**
				* Singular and plural are both listed because the page is named by
				* whoever creates it - staging was slugged "common-workflow" while
				* local used "common-workflows", and a lookup that missed simply fell
				* back to the Features trail with no visible error.
				*/
				$candidates[ Workflow_Taxonomy::TAXONOMY ] = array(
					'slugs' => array(
						'common-workflows',
						'common-workflow',
						'workflows',
						'workflow',
						'common-workflows-article',
						'common-workflow-article',
					),
					'title' => 'Common Workflows',
				);
			}

			$map = array();

			foreach( $candidates as $taxonomy => $candidate ){
				$page = null;

				foreach( $candidate['slugs'] as $slug ){
					$page = get_page_by_path( $slug );

					if( $page ){
						break;
					}
				}

				if( !$page ){
					$found = get_posts( array(
						'post_type'   => 'page',
						'title'       => $candidate['title'],
						'numberposts' => 1,
						'post_status' => 'publish',
					) );

					$page = !empty( $found ) ? $found[0] : null;
				}

				/**
				* Last resort: the page that actually lists this section.
				*
				* Slugs and titles are chosen by whoever creates the page and vary
				* between environments, but the page carrying a card block for this
				* taxonomy is the section's landing page by definition - so this
				* finds it however it was named.
				*/
				if( !$page ){
					$page = self::find_page_listing( $taxonomy );
				}

				$map[ $taxonomy ] = $page ? (int) $page->ID : 0;
			}

			update_option( 'release_breadcrumb_section_pages', $map, false );

			return $map;
		}

		/**
		* Add ?release=slug to article links shown inside a release listing.
		*
		* Without this, opening an article in a new tab loses the referrer and the
		* trail falls back to the features section.
		*
		* @param (String) $permalink The article URL
		* @param (Object) $post The article
		* @return (String) The URL, possibly with the release slug appended
		*/
		function add_release_context_to_link( $permalink, $post ){
			if( is_admin() || !is_object( $post ) || 'ht_kb' !== $post->post_type ){
				return $permalink;
			}

			//only while rendering a release category archive
			if( !is_tax( array_keys( self::sections() ) ) ){
				return $permalink;
			}

			$term = get_queried_object();

			if( !$term || is_wp_error( $term ) || empty( $term->slug ) ){
				return $permalink;
			}

			$sections = self::sections();

			if( empty( $sections[ $term->taxonomy ] ) ){
				return $permalink;
			}

			//?release= on a release archive, ?workflow= on a workflow archive
			return add_query_arg( $sections[ $term->taxonomy ], $term->slug, $permalink );
		}

	} //end class
} //end class exists
