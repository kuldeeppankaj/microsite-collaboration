<?php
/**
* Document_Library_Rest
*
* Serves locally rendered Office documents to the popup.
*
* The popup fetches HTML from this route rather than embedding it in the page,
* so a page with many documents stays small and nothing is converted until a
* visitor actually opens it.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'Document_Library_Rest' ) ){

	class Document_Library_Rest {

		const NAMESPACE_V1 = 'knowall-child/v1';

		//Constructor
		function __construct(){
			add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		}

		/**
		* Register the preview route.
		*/
		function register_routes(){
			register_rest_route( self::NAMESPACE_V1, '/document-preview/(?P<id>\d+)', array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_preview' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'id' => array(
						'required'          => true,
						'validate_callback' => function( $value ){
							return is_numeric( $value ) && (int) $value > 0;
						},
						'sanitize_callback' => 'absint',
					),
				),
			) );
		}

		/**
		* Who may read a preview.
		*
		* The route only ever returns the text of an attachment, so it mirrors
		* what a visitor could already read by opening the file: allowed when the
		* attachment is published and its parent post is publicly viewable.
		* Anything private requires the capability to read that parent.
		*
		* @param (Object) $request The REST request
		* @return (Bool|Object) True when allowed, WP_Error otherwise
		*/
		function check_permission( $request ){
			$id         = absint( $request['id'] );
			$attachment = get_post( $id );

			if( !$attachment || 'attachment' !== $attachment->post_type ){
				return new WP_Error( 'dl_not_found', __( 'Document not found.', 'knowall-child' ), array( 'status' => 404 ) );
			}

			//an attachment attached to a post inherits that post's visibility
			$parent_id = (int) $attachment->post_parent;

			if( $parent_id > 0 ){
				$parent = get_post( $parent_id );

				if( $parent && 'publish' !== $parent->post_status ){
					if( !current_user_can( 'read_post', $parent_id ) ){
						return new WP_Error( 'dl_forbidden', __( 'You cannot view this document.', 'knowall-child' ), array( 'status' => 403 ) );
					}
				}

				//a password protected parent must not leak its documents
				if( $parent && !empty( $parent->post_password ) && post_password_required( $parent ) ){
					return new WP_Error( 'dl_forbidden', __( 'You cannot view this document.', 'knowall-child' ), array( 'status' => 403 ) );
				}
			}

			if( 'inherit' !== $attachment->post_status && 'publish' !== $attachment->post_status ){
				if( !current_user_can( 'read_post', $id ) ){
					return new WP_Error( 'dl_forbidden', __( 'You cannot view this document.', 'knowall-child' ), array( 'status' => 403 ) );
				}
			}

			return true;
		}

		/**
		* Return the rendered document.
		* @param (Object) $request The REST request
		* @return (Object) REST response
		*/
		function get_preview( $request ){
			require_once dirname( __FILE__ ) . '/class-document-library-docx.php';

			$id   = absint( $request['id'] );
			$path = get_attached_file( $id );

			if( !$path || !file_exists( $path ) ){
				return new WP_Error( 'dl_missing_file', __( 'The document file is missing.', 'knowall-child' ), array( 'status' => 404 ) );
			}

			$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );

			if( !Document_Library_Docx::can_render( $ext ) ){
				return new WP_Error( 'dl_unsupported', __( 'This document type cannot be previewed on the server.', 'knowall-child' ), array( 'status' => 415 ) );
			}

			$html = Document_Library_Docx::render_attachment( $id );

			if( '' === $html ){
				return new WP_Error( 'dl_empty', __( 'The document could not be read.', 'knowall-child' ), array( 'status' => 422 ) );
			}

			return rest_ensure_response( array(
				'id'   => $id,
				'ext'  => $ext,
				'html' => $html,
			) );
		}

	}
}
