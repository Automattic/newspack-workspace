<?php
/**
 * Builds the default content of a single-column transactional email.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPressVIPMinimum.Security.Mustache.OutputNotation

/**
 * Builds the editor markup and the pre-rendered HTML of an email template that
 * follows the layout of the other reader emails: logo, heading, paragraphs, an
 * optional button and note, a contact line and the site footer.
 */
final class Email_Template {
	/**
	 * Build a template.
	 *
	 * @param array $args {
	 *     Template content. Strings may hold email placeholders.
	 *
	 *     @type string   $title      Heading, also the email subject unless `subject` is given.
	 *     @type string   $subject    Optional. Email subject, when it differs from the heading.
	 *     @type string[] $paragraphs Body paragraphs.
	 *     @type array    $button     Optional. `text` and `url` of the button.
	 *     @type string   $note       Optional. Small print under the button.
	 *     @type string   $footer     Why the reader got the email, with `%s` for the site link.
	 *     @type bool     $contact    Optional. Whether to end with the contact line. Default true.
	 * }
	 * @return array Template with `post_title`, `post_content` and `email_html`.
	 */
	public static function build( array $args ): array {
		$args = wp_parse_args(
			$args,
			[
				'title'      => '',
				'subject'    => '',
				'paragraphs' => [],
				'button'     => [],
				'note'       => '',
				'footer'     => '',
				'contact'    => true,
			]
		);

		[
			'primary_color'      => $primary_color,
			'primary_text_color' => $primary_text_color,
		] = newspack_get_theme_colors();

		[
			'block_markup' => $social_links,
			'html_markup'  => $social_links_html,
		] = newspack_get_social_markup( $primary_text_color );

		$contact = $args['contact'] ? sprintf(
			/* translators: %s: site admin email address. */
			__( 'Questions? Contact us at %s.', 'newspack-plugin' ),
			'*CONTACT_EMAIL*'
		) : '';

		return [
			'post_title'   => '' !== $args['subject'] ? $args['subject'] : $args['title'],
			'post_content' => self::get_block_markup( $args, $contact, $social_links ),
			'email_html'   => self::get_email_html( $args, $contact, $social_links_html, $primary_color, $primary_text_color ),
		];
	}

	/**
	 * The editor's block markup.
	 *
	 * @param array  $args         Template content.
	 * @param string $contact      Contact line.
	 * @param string $social_links Social links block markup.
	 * @return string
	 */
	private static function get_block_markup( array $args, string $contact, string $social_links ): string {
		$markup = '<!-- wp:group {"style":{"spacing":{"padding":{"top":"56px","bottom":"56px","left":"56px","right":"56px"}},"elements":{"link":{"color":{"textColor":"primary","text":"var:preset|color|primary"}}}},"layout":{"type":"constrained"}} -->
	<div class="wp-block-group has-link-color" style="padding-top:56px;padding-right:56px;padding-bottom:56px;padding-left:56px">

	<!-- wp:site-logo {"width":125} /-->

	<!-- wp:heading {"style":{"typography":{"fontSize":"30px","fontStyle":"normal","fontWeight":"500","letterSpacing":"-0.01em","lineHeight":"1.2"}}} -->
	<h2 class="wp-block-heading" style="font-size:30px;font-style:normal;font-weight:500;letter-spacing:-0.01em;line-height:1.2">' . $args['title'] . '</h2>
	<!-- /wp:heading -->
';

		foreach ( $args['paragraphs'] as $paragraph ) {
			$markup .= '
	<!-- wp:paragraph -->
	<p>' . $paragraph . '</p>
	<!-- /wp:paragraph -->
';
		}

		if ( ! empty( $args['button']['text'] ) && ! empty( $args['button']['url'] ) ) {
			$markup .= '
	<!-- wp:buttons {"layout":{"type":"flex","orientation":"horizontal","flexWrap":"nowrap","justifyContent":"left"},"style":{"typography":{"fontStyle":"normal","fontWeight":"400"}},"fontSize":"medium"} -->
	<div class="wp-block-buttons has-custom-font-size has-medium-font-size" style="font-style:normal;font-weight:400">
	<!-- wp:button {"textAlign":"center","backgroundColor":"primary","style":{"border":{"radius":"4px"},"elements":{"link":{"color":{"text":"secondary"}}}}} -->
	<div class="wp-block-button">
	<a class="wp-block-button__link has-primary-background-color has-background has-link-color has-text-align-center wp-element-button" href="' . $args['button']['url'] . '" style="border-radius:4px">' . $args['button']['text'] . '</a>
	</div>
	<!-- /wp:button -->
	</div>
	<!-- /wp:buttons -->
';
		}

		if ( $args['note'] ) {
			$markup .= '
	<!-- wp:paragraph {"fontSize":"small"} -->
	<p class="has-small-font-size">' . $args['note'] . '</p>
	<!-- /wp:paragraph -->
';
		}

		if ( $contact ) {
			$markup .= '
	<!-- wp:paragraph -->
	<p>' . $contact . '</p>
	<!-- /wp:paragraph -->
';
		}

		$markup .= '
	</div>
	<!-- /wp:group -->';

		$markup .= '<!-- wp:group {"style":{"spacing":{"padding":{"top":"56px","bottom":"56px","left":"56px","right":"56px"}},"elements":{"link":{"color":{"text":"primary-text"}}}},"backgroundColor":"primary","textColor":"primary-text","className":"has-secondary-color has-secondary-text-color ' . Emails::POST_TYPE . '-has-primary-text-color","layout":{"type":"constrained"}} -->
	<div class="wp-block-group has-secondary-color has-secondary-text-color has-primary-text-color has-primary-background-color has-text-color has-background has-link-color ' . Emails::POST_TYPE . '-has-primary-text-color" style="padding-top:56px;padding-right:56px;padding-bottom:56px;padding-left:56px">' .

		$social_links .

		'<!-- wp:paragraph {"fontSize":"small"} -->
	<p class="has-small-font-size">*SITE_CONTACT*<br>' . sprintf( $args['footer'], '<a href="*SITE_URL*">*SITE_URL*</a>' ) . '</p>
	<!-- /wp:paragraph -->

	</div>
	<!-- /wp:group -->';

		return $markup;
	}

	/**
	 * Open a row of the pre-rendered email body.
	 *
	 * @param string $column_class Extra column classes.
	 * @return string
	 */
	private static function open_row( string $column_class = '' ): string {
		return '<!--[if mso | IE]><table align="center" border="0" cellpadding="0" cellspacing="0" class="" role="presentation" style="width:488px;" width="488" ><tr><td style="line-height:0px;font-size:0px;mso-line-height-rule:exactly;"><![endif]-->
					<div style="margin:0px auto;max-width:488px;"><table align="center" border="0" cellpadding="0" cellspacing="0" role="presentation" style="width:100%;"><tbody><tr><td style="direction:ltr;font-size:0px;padding:0;text-align:center;"><!--[if mso | IE]><table role="presentation" border="0" cellpadding="0" cellspacing="0"><tr><td class="" style="vertical-align:top;width:488px;" ><![endif]-->
						<div class="mj-column-per-100 mj-outlook-group-fix' . $column_class . '" style="font-size:0px;text-align:left;direction:ltr;display:inline-block;vertical-align:top;width:100%;"><table border="0" cellpadding="0" cellspacing="0" role="presentation" width="100%"><tbody><tr><td style="vertical-align:top;padding:12px;"><table border="0" cellpadding="0" cellspacing="0" role="presentation" width="100%"><tbody><tr><td align="left" style="font-size:0px;padding:0;word-break:break-word;">';
	}

	/**
	 * Close a row of the pre-rendered email body.
	 *
	 * @return string
	 */
	private static function close_row(): string {
		return '</td></tr></tbody></table></td></tr></tbody></table></div><!--[if mso | IE]></td></tr></table><![endif]--></td></tr></tbody></table></div><!--[if mso | IE]></td></tr></table><![endif]-->
';
	}

	/**
	 * A text row of the pre-rendered email body.
	 *
	 * @param string $content   Inner markup.
	 * @param string $font_size Font size.
	 * @param string $color     Text color.
	 * @return string
	 */
	private static function text_row( string $content, string $font_size = '16px', string $color = '#000000' ): string {
		return self::open_row() . '<div style="font-family:Arial;font-size:' . $font_size . ';line-height:1.5;text-align:left;color:' . $color . ';">' . $content . '</div>' . self::close_row();
	}

	/**
	 * The pre-rendered email HTML.
	 *
	 * @param array  $args               Template content.
	 * @param string $contact            Contact line.
	 * @param string $social_links_html  Social links HTML.
	 * @param string $primary_color      Primary color.
	 * @param string $primary_text_color Text color on the primary color.
	 * @return string
	 */
	private static function get_email_html( array $args, string $contact, string $social_links_html, string $primary_color, string $primary_text_color ): string {
		$body  = self::open_row() . '<table border="0" cellpadding="0" cellspacing="0" role="presentation" style="border-collapse:collapse;border-spacing:0px;"><tbody><tr><td style="width:125px;"><a href="*SITE_URL*" target="_blank"><img src="*SITE_LOGO*" style="border:0;display:block;outline:none;text-decoration:none;height:auto;width:100%;font-size:13px;" width="125" height="auto"></a></td></tr></tbody></table>' . self::close_row();
		$body .= self::text_row( '<h2 class="wp-block-heading" style="font-size:30px;font-style:normal;font-weight:500;letter-spacing:-0.01em;line-height:1.2">' . esc_html( $args['title'] ) . '</h2>' );
		foreach ( $args['paragraphs'] as $paragraph ) {
			$body .= self::text_row( '<p>' . $paragraph . '</p>' );
		}
		if ( ! empty( $args['button']['text'] ) && ! empty( $args['button']['url'] ) ) {
			$body .= self::open_row( ' mj-column-has-width' ) . '<table border="0" cellpadding="0" cellspacing="0" role="presentation" style="border-collapse:separate;line-height:100%;"><tbody><tr><td align="center" bgcolor="' . esc_attr( $primary_color ) . ' !important" role="presentation" style="border:none;border-radius:4px;cursor:auto;mso-padding-alt:12px 24px;background:' . esc_attr( $primary_color ) . ' !important;" valign="middle"><a href="' . $args['button']['url'] . '" style="display:inline-block;background:' . esc_attr( $primary_color ) . ' !important;color:' . esc_attr( $primary_text_color ) . ' !important;font-family:Arial;font-size:16px;font-weight:bold;line-height:1.5;margin:0;text-decoration:none;text-transform:none;padding:12px 24px;mso-padding-alt:0px;border-radius:4px;" target="_blank">' . $args['button']['text'] . '</a></td></tr></tbody></table>' . self::close_row();
		}
		if ( $args['note'] ) {
			$body .= self::text_row( '<p class="has-small-font-size">' . $args['note'] . '</p>', '12px' );
		}
		if ( $contact ) {
			$body .= self::text_row( '<p>' . $contact . '</p>' );
		}

		$footer  = self::open_row() . '<!--[if mso | IE]><table align="left" border="0" cellpadding="0" cellspacing="0" role="presentation" ><tr><td><![endif]-->' . $social_links_html . '<!--[if mso | IE]></td></td></tr></table><![endif]-->' . self::close_row();
		$footer .= self::text_row(
			'<p class="has-small-font-size">*SITE_CONTACT*<br> ' . sprintf( $args['footer'], '<a style="color:' . esc_attr( $primary_text_color ) . ' !important" href="*SITE_URL*">*SITE_URL*</a>' ) . '</p>',
			'12px',
			esc_attr( $primary_text_color )
		);

		return '
	<!doctype html>
	<html lang="und" dir="auto" xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">
		<head>
			<title>' . esc_html( $args['title'] ) . '</title>
			<!--[if !mso]><!-->
			<meta http-equiv="X-UA-Compatible" content="IE=edge">
			<!--<![endif]-->
			<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
			<meta name="viewport" content="width=device-width,initial-scale=1">
			<style type="text/css">
				#outlook a { padding:0; }
				body { margin:0;padding:0;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%; }
				table, td { border-collapse:collapse;mso-table-lspace:0pt;mso-table-rspace:0pt; }
				img { border:0;height:auto;line-height:100%; outline:none;text-decoration:none;-ms-interpolation-mode:bicubic; }
				p { display:block;margin:13px 0; }
			</style>
			<!--[if mso]>
			<noscript>
			<xml>
			<o:OfficeDocumentSettings>
			<o:AllowPNG/>
			<o:PixelsPerInch>96</o:PixelsPerInch>
			</o:OfficeDocumentSettings>
			</xml>
			</noscript>
			<![endif]-->
			<!--[if lte mso 11]>
			<style type="text/css">
			.mj-outlook-group-fix { width:100% !important; }
			</style>
			<![endif]-->
			<style type="text/css">
				@media only screen and (min-width:480px) {
					.mj-column-per-100 { width:100% !important; max-width: 100%; }
				}
			</style>
			<style media="screen and (min-width:480px)">
				.moz-text-html .mj-column-per-100 { width:100% !important; max-width: 100%; }
			</style>
			<style type="text/css">
				@media only screen and (max-width:479px) {
					table.mj-full-width-mobile { width: 100% !important; }
					td.mj-full-width-mobile { width: auto !important; }
				}
			</style>
			<style type="text/css">
				p {
					margin-top: 0 !important;
					margin-bottom: 0 !important;
				}
				a {
					color: ' . esc_attr( $primary_color ) . '!important;
					text-decoration: underline;
				}
				a:active, a:focus, a:hover {
					text-decoration: none;
				}
				a:focus {
					outline: thin dotted #000;
				}
				h1, h2, h3, h4, h5, h6 {
					margin-top: 0;
					margin-bottom: 0;
				}
				h2 {
					font-size: 1.875em;
					line-height: 1.2;
					letter-spacing: -0.01em;
				}
				@media all and (max-width: 590px) {
					img {
						height: auto !important;
					}
				}
				.social-element img {
					border-radius: 0 !important;
				}
				.mj-column-has-width .has-background,
				.mj-column-per-50 .has-background {
					padding: 12px;
				}
				#canspamBarWrapper {
					border: 0 !important;
				}
				.has-primary-color { color: ' . esc_attr( $primary_color ) . '; }
			</style>
		</head>
		<body style="word-spacing:normal;background-color:#ffffff;">
			<div style="background-color:#ffffff;" lang="und" dir="auto"><!--[if mso | IE]><table align="center" border="0" cellpadding="0" cellspacing="0" class="" role="presentation" style="width:600px;" width="600" bgcolor="#ffffff !important"><tr><td style="line-height:0px;font-size:0px;mso-line-height-rule:exactly;"><![endif]-->
				<div style="margin:0px auto;max-width:600px;">
					<table align="center" border="0" cellpadding="0" cellspacing="0" role="presentation" style="width:100%;"><tbody><tr><td style="direction:ltr;font-size:0px;padding:56px 56px 56px 56px;text-align:center;"><!--[if mso | IE]><table role="presentation" border="0" cellpadding="0" cellspacing="0"><tr><td class="" width="600px" ><![endif]-->
					' . $body . '
					<!--[if mso | IE]></td></tr></table><![endif]--></td></tr></tbody></table></div><!--[if mso | IE]></td></tr></table><table align="center" border="0" cellpadding="0" cellspacing="0" class="" role="presentation" style="width:600px;" width="600" bgcolor="' . esc_attr( $primary_color ) . ' !important" ><tr><td style="line-height:0px;font-size:0px;mso-line-height-rule:exactly;"><![endif]-->
				<div style="background:' . esc_attr( $primary_color ) . ' !important;background-color:' . esc_attr( $primary_color ) . ' !important;margin:0px auto;max-width:600px;"><table align="center" border="0" cellpadding="0" cellspacing="0" role="presentation" style="background:' . esc_attr( $primary_color ) . ' !important;background-color:' . esc_attr( $primary_color ) . ' !important;width:100%;"><tbody><tr><td style="direction:ltr;font-size:0px;padding:56px 56px 56px 56px;text-align:center;"><!--[if mso | IE]><table role="presentation" border="0" cellpadding="0" cellspacing="0"><tr><td class="" width="600px" ><![endif]-->
					' . $footer . '
					<!--[if mso | IE]></td></tr></table><![endif]--></td></tr></tbody></table></div><!--[if mso | IE]></td></tr></table><![endif]-->
			</div>
		</body>
	</html>';
	}
}
