<?php
/**
 * Voice ADD for HivePress — частина, що працює з оголошеннями HivePress.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_notices', function () {
	if ( ! post_type_exists( 'hp_listing' ) && current_user_can( 'manage_options' ) && did_action( 'init' ) ) {
		echo '<div class="notice notice-error"><p><strong>Voice ADD for HivePress:</strong> ' . esc_html( vahpp_t( 'потрібен активний плагін HivePress.', 'the HivePress plugin must be active.' ) ) . '</p></div>';
	}
} );

function vahpp_role_caps() {
	return array(
		'read'                  => true,
		'upload_files'          => true,
		'edit_posts'            => true,
		'edit_published_posts'  => true,
		'publish_posts'         => true,
	);
}

/* ---------------------------- ПОЛЯ ---------------------------- */
function vahpp_base_fields() {
	return array(
		array( 'key' => 'title', 'ua' => 'Заголовок', 'en' => 'Title', 'aliases' => array( 'назва', 'name', 'название', 'заголовок оголошення' ), 'kind' => 'text', 'tpl' => true,
			'ex' => array( 'Продаю велосипед', 'Selling a bike' ), 'desc' => array( 'Заголовок оголошення', 'Listing title' ) ),
		array( 'key' => 'category', 'ua' => 'Категорія', 'en' => 'Category', 'aliases' => array( 'категорії', 'categories', 'категория' ), 'kind' => 'list', 'join' => ', ', 'tpl' => true,
			'ex' => array( 'Транспорт > Велосипеди', 'Transport > Bikes' ), 'desc' => array( 'Категорія оголошення (вкладену — через «>»)', 'Listing category (nested with “>”)' ) ),
		array( 'key' => 'description', 'ua' => 'Опис', 'en' => 'Description', 'aliases' => array( 'описание', 'content', 'текст' ), 'kind' => 'text', 'tpl' => true,
			'ex' => array( 'Майже новий, мало їздили', 'Almost new, barely used' ), 'desc' => array( 'Текст оголошення', 'Listing text' ) ),
		array( 'key' => 'attribute', 'ua' => 'Атрибут', 'en' => 'Attribute', 'aliases' => array( 'атрибути', 'attributes' ), 'kind' => 'attr', 'tpl' => true,
			'ex' => array( 'Атрибут місто значення Київ', 'Attribute city value Kyiv' ), 'desc' => array( 'Скажіть «Атрибут», назву поля HivePress, слово «значення» і значення; можна повторювати', 'Say “Attribute”, the HivePress field name, the word “value” and the value; repeatable' ) ),
	);
}

/**
 * Атрибути, створені в HivePress (Оголошення → Атрибути).
 * Беремо готовий список із HivePress; якщо API недоступне — читаємо записи hp_listing_attribute.
 * Повертає: [ slug, label, tax (таксономія варіантів або ''), meta (ключ мета-поля) ].
 */
function vahpp_attribute_list() {
	static $cache = null;
	if ( null !== $cache ) {
		return $cache;
	}
	$cache = array();
	if ( function_exists( 'hivepress' ) && isset( hivepress()->attribute ) && method_exists( hivepress()->attribute, 'get_attributes' ) ) {
		foreach ( (array) hivepress()->attribute->get_attributes( 'listing' ) as $name => $a ) {
			$tax     = taxonomy_exists( 'hp_listing_' . $name ) ? 'hp_listing_' . $name : '';
			$cache[] = array( 'slug' => $name, 'label' => isset( $a['label'] ) ? $a['label'] : $name, 'tax' => $tax, 'meta' => 'hp_' . $name );
		}
		if ( $cache ) {
			return $cache;
		}
	}
	if ( post_type_exists( 'hp_listing_attribute' ) ) {
		$posts = get_posts( array( 'post_type' => 'hp_listing_attribute', 'post_status' => 'publish', 'numberposts' => 500, 'orderby' => 'menu_order', 'order' => 'ASC' ) );
		foreach ( $posts as $post ) {
			$base    = str_replace( '-', '_', sanitize_title( urldecode( $post->post_name ) ) );
			$tname   = substr( $base, 0, 21 );
			$tax     = taxonomy_exists( 'hp_listing_' . $tname ) ? 'hp_listing_' . $tname : '';
			$cache[] = array( 'slug' => $tax ? $tname : substr( $base, 0, 29 ), 'label' => $post->post_title, 'tax' => $tax, 'meta' => 'hp_' . substr( $base, 0, 29 ) );
		}
	}
	return $cache;
}

function vahpp_dynamic_fields() {
	return array(); // атрибути диктуються єдиним маяком «Атрибут»
}

/** Атрибути HivePress у форматі, спільному з ядром плагіна. */
function vahpp_attr_defs() {
	$out = array();
	foreach ( vahpp_attribute_list() as $a ) {
		$out[] = array( 'key' => 'attr:' . $a['slug'], 'slug' => $a['slug'], 'label' => $a['label'], 'tax' => $a['tax'], 'meta' => $a['meta'] );
	}
	return $out;
}

function vahpp_attr_by_key( $key ) {
	foreach ( vahpp_attr_defs() as $a ) {
		if ( $a['key'] === $key ) {
			return $a;
		}
	}
	return null;
}

/* ---------------------------- ІНСТРУКЦІЇ ---------------------------- */
function vahpp_extra_instructions() {
	$blocks = array();

	ob_start();
	$list = vahpp_attribute_list();
	if ( $list ) {
		echo '<table class="va-table"><thead><tr><th>' . esc_html( vahpp_t( 'Скажіть', 'Say' ) ) . '</th><th>' . esc_html( vahpp_t( 'Тип', 'Type' ) ) . '</th><th>' . esc_html( vahpp_t( 'Варіанти у вашому HivePress', 'Options in your HivePress' ) ) . '</th></tr></thead><tbody>';
		foreach ( $list as $a ) {
			$t = $a['tax'] ? get_terms( array( 'taxonomy' => $a['tax'], 'hide_empty' => false, 'number' => 30, 'fields' => 'names' ) ) : array();
			$t = is_wp_error( $t ) ? array() : $t;
			echo '<tr><td><b>' . esc_html( vahpp_t( 'Атрибут ', 'Attribute ' ) . $a['label'] ) . '</b><br><span class="va-muted">' . esc_html( vahpp_t( 'значення ', 'value ' ) ) . '…</span></td><td>' . esc_html( $a['tax'] ? vahpp_t( 'вибір', 'choice' ) : vahpp_t( 'текст / число', 'text / number' ) ) . '</td><td>' . ( $t ? esc_html( implode( ', ', $t ) ) : '<span class="va-muted">—</span>' ) . '</td></tr>';
		}
		echo '</tbody></table>';
	} else {
		echo '<p>' . esc_html( vahpp_t( 'Атрибути HivePress не знайдено (Оголошення → Атрибути). Доступні лише базові поля.', 'No HivePress attributes found (Listings → Attributes). Only the basic fields are available.' ) ) . '</p>';
	}
	echo '<p>' . esc_html( vahpp_t( 'Атрибути спочатку створює адміністратор у HivePress (Оголошення → Атрибути) — вони автоматично з’являються в цій інструкції та працюють як маяки: «Місто Київ» = «Атрибут місто значення Київ». Нові значення (варіанти вибору), категорії створюються автоматично.', 'Attributes are first created by the administrator in HivePress (Listings → Attributes) — they appear in these instructions automatically and work as beacons: “City Kyiv” = “Attribute city value Kyiv”. New option values and categories are created automatically.' ) ) . '</p><p>' . esc_html( vahpp_t( 'Як диктувати:', 'How to dictate:' ) ) . '</p><pre class="va-pre">' . esc_html( vahpp_t( 'Атрибут місто значення Київ Атрибут стан значення новий', 'Attribute city value Kyiv Attribute condition value new' ) ) . '</pre>';
	$blocks[] = array( 'id' => 'va_i_attrs', 'title' => vahpp_t( 'Атрибути оголошень (з HivePress)', 'Listing attributes (from HivePress)' ), 'html' => ob_get_clean() );

	ob_start();
	$cats = taxonomy_exists( 'hp_listing_category' ) ? get_terms( array( 'taxonomy' => 'hp_listing_category', 'hide_empty' => false, 'number' => 60, 'fields' => 'names' ) ) : array();
	if ( $cats && ! is_wp_error( $cats ) ) {
		echo '<p>' . esc_html( implode( ' · ', $cats ) ) . '</p>';
	} else {
		echo '<p>' . esc_html( vahpp_t( 'Категорій ще немає — нові створюються автоматично.', 'No categories yet — new ones are created automatically.' ) ) . '</p>';
	}
	$blocks[] = array( 'id' => 'va_i_cats', 'title' => vahpp_t( 'Ваші категорії', 'Your categories' ), 'html' => ob_get_clean() );

	return $blocks;
}

/* ---------------------------- SKU / АРТИКУЛ, КОРИСТУВАЧ & CSV ---------------------------- */
/** Знаходить атрибут HivePress, який відповідає за артикул (SKU). */
function vahpp_find_sku_attr() {
	$candidates = array( 'sku', 'artikul', 'articul', 'article', 'vendor_code', 'артикул', 'код', 'код товару' );
	foreach ( vahpp_attr_defs() as $a ) {
		$sn = vahpp_norm( $a['slug'] );
		$ln = vahpp_norm( $a['label'] );
		if ( in_array( $sn, $candidates, true ) || in_array( $ln, $candidates, true ) ) {
			return $a;
		}
	}
	return null;
}

function vahpp_get_listing_sku( $pid ) {
	$sku_attr = vahpp_find_sku_attr();
	if ( $sku_attr ) {
		$v = $sku_attr['tax'] ? vahpp_term_names_csv( $pid, $sku_attr['tax'] ) : (string) get_post_meta( $pid, $sku_attr['meta'], true );
		if ( '' !== trim( $v ) ) {
			return trim( $v );
		}
	}
	foreach ( array( 'hp_sku', '_sku', 'hp_artikul', 'hp_articul', 'hp_article', 'sku' ) as $mk ) {
		$v = trim( (string) get_post_meta( $pid, $mk, true ) );
		if ( '' !== $v ) {
			return $v;
		}
	}
	return '';
}

function vahpp_save_listing_sku( $pid, $sku ) {
	$sku = sanitize_text_field( trim( (string) $sku ) );
	if ( '' === $sku ) {
		return;
	}
	$sku_attr = vahpp_find_sku_attr();
	if ( $sku_attr ) {
		if ( $sku_attr['tax'] ) {
			$tids = vahpp_term_ids( array( $sku ), $sku_attr['tax'] );
			if ( $tids ) {
				wp_set_object_terms( $pid, $tids, $sku_attr['tax'] );
			}
		} else {
			update_post_meta( $pid, $sku_attr['meta'], $sku );
		}
	} else {
		update_post_meta( $pid, 'hp_sku', $sku );
	}
}

function vahpp_find_listing_by_sku( $sku ) {
	$sku = sanitize_text_field( trim( (string) $sku ) );
	if ( '' === $sku || ! post_type_exists( 'hp_listing' ) ) {
		return 0;
	}
	$statuses = array( 'publish', 'draft', 'pending', 'private' );
	$sku_attr = vahpp_find_sku_attr();
	if ( $sku_attr && ! empty( $sku_attr['tax'] ) && taxonomy_exists( $sku_attr['tax'] ) ) {
		$ids = get_posts( array(
			'post_type'        => 'hp_listing',
			'post_status'      => $statuses,
			'posts_per_page'   => 1,
			'fields'           => 'ids',
			'suppress_filters' => true,
			'no_found_rows'    => true,
			'tax_query'        => array(
				array(
					'taxonomy' => $sku_attr['tax'],
					'field'    => 'name',
					'terms'    => $sku,
				),
			),
		) );
		if ( ! empty( $ids ) ) {
			return (int) $ids[0];
		}
	}
	$keys = array( 'hp_sku', '_sku', 'hp_artikul', 'hp_articul', 'hp_article', 'sku' );
	if ( $sku_attr && ! empty( $sku_attr['meta'] ) ) {
		array_unshift( $keys, $sku_attr['meta'] );
		$keys = array_values( array_unique( $keys ) );
	}
	$mq = array( 'relation' => 'OR' );
	foreach ( $keys as $mk ) {
		$mq[] = array( 'key' => $mk, 'value' => $sku, 'compare' => '=' );
	}
	$ids = get_posts( array(
		'post_type'        => 'hp_listing',
		'post_status'      => $statuses,
		'posts_per_page'   => 1,
		'fields'           => 'ids',
		'suppress_filters' => true,
		'no_found_rows'    => true,
		'meta_query'       => $mq,
	) );
	return ! empty( $ids ) ? (int) $ids[0] : 0;
}

function vahpp_extract_sku_from_data( array $d ) {
	if ( isset( $d['__sku'] ) && '' !== trim( (string) $d['__sku'] ) ) {
		return trim( (string) $d['__sku'] );
	}
	$sku_attr = vahpp_find_sku_attr();
	if ( $sku_attr && isset( $d[ $sku_attr['key'] ] ) && '' !== trim( (string) $d[ $sku_attr['key'] ] ) ) {
		return trim( (string) $d[ $sku_attr['key'] ] );
	}
	foreach ( $d as $k => $v ) {
		if ( 0 === strpos( $k, 'attr:' ) && '' !== trim( (string) $v ) && preg_match( '/(sku|artik|artic|артикул)/iu', $k ) ) {
			return trim( (string) $v );
		}
	}
	return '';
}

/**
 * Знаходить існуючого користувача WordPress за ID, email, user_login, user_nicename або display_name.
 * Використовується для колонки «Користувач» (__author) — НЕ перетинається з атрибутом «Автор книги».
 */
function vahpp_resolve_user_id( $value ) {
	static $cache = array();
	$raw          = trim( (string) $value );
	if ( '' === $raw ) {
		return 0;
	}
	$ck = strtolower( $raw );
	if ( isset( $cache[ $ck ] ) ) {
		return $cache[ $ck ];
	}
	$uid = 0;
	if ( ctype_digit( $raw ) ) {
		$u = get_user_by( 'id', absint( $raw ) );
		if ( $u ) {
			$uid = (int) $u->ID;
		}
	}
	if ( ! $uid && is_email( $raw ) ) {
		$u = get_user_by( 'email', $raw );
		if ( $u ) {
			$uid = (int) $u->ID;
		}
	}
	if ( ! $uid ) {
		$u = get_user_by( 'login', $raw );
		if ( $u ) {
			$uid = (int) $u->ID;
		}
	}
	if ( ! $uid ) {
		$slug = sanitize_title( $raw );
		if ( '' !== $slug ) {
			$u = get_user_by( 'slug', $slug );
			if ( $u ) {
				$uid = (int) $u->ID;
			}
		}
	}
	if ( ! $uid ) {
		global $wpdb;
		$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $raw, 'UTF-8' ) : strtolower( $raw );
		$found = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->users} WHERE LOWER(display_name) = %s LIMIT 1",
				$lower
			)
		);
		if ( $found > 0 ) {
			$uid = $found;
		}
	}
	$cache[ $ck ] = $uid;
	return $uid;
}

/** Повертає ID профілю продавця HivePress (hp_vendor) для користувача WordPress, якщо він існує. */
function vahpp_find_vendor_post_id( $user_id ) {
	static $vcache = array();
	$user_id       = absint( $user_id );
	if ( ! $user_id || ! post_type_exists( 'hp_vendor' ) ) {
		return 0;
	}
	if ( isset( $vcache[ $user_id ] ) ) {
		return $vcache[ $user_id ];
	}
	$ids = get_posts( array(
		'post_type'        => 'hp_vendor',
		'post_status'      => array( 'publish', 'draft', 'pending' ),
		'author'           => $user_id,
		'posts_per_page'   => 1,
		'fields'           => 'ids',
		'suppress_filters' => true,
		'no_found_rows'    => true,
	) );
	$vcache[ $user_id ] = ! empty( $ids ) ? (int) $ids[0] : 0;
	return $vcache[ $user_id ];
}

function vahpp_format_listing_author( $author_id ) {
	static $acache = array();
	$author_id     = absint( $author_id );
	if ( ! $author_id ) {
		return '';
	}
	if ( isset( $acache[ $author_id ] ) ) {
		return $acache[ $author_id ];
	}
	$u                    = get_userdata( $author_id );
	$acache[ $author_id ] = $u ? (string) $u->user_login : '';
	return $acache[ $author_id ];
}

function vahpp_csv_columns() {
	$cols     = array();
	$cols[]   = array( 'ID', '__id' );
	$sku_attr = vahpp_find_sku_attr();
	if ( ! $sku_attr ) {
		$cols[] = array( vahpp_t( 'Артикул', 'SKU' ), '__sku' );
	}
	$cols[] = array( vahpp_t( 'Користувач', 'User' ), '__author' );
	foreach ( array( 'title', 'category', 'description' ) as $k ) {
		$cols[] = array( vahpp_label( vahpp_field_def( $k ) ), $k );
	}
	foreach ( vahpp_attr_defs() as $a ) {
		$cols[] = array( vahpp_t( 'Атрибут ', 'Attribute ' ) . $a['label'], $a['key'] );
	}
	$cols[] = array( 'Images', '__images' );
	return $cols;
}

/** Опис усіх цільових полів для інтерактивного аналізу та підстановки колонок CSV. */
function vahpp_csv_target_defs() {
	$sku_attr = vahpp_find_sku_attr();
	$sku_key  = $sku_attr ? $sku_attr['key'] : '__sku';
	$out      = array();
	foreach ( array(
		'seo_title' => vahpp_t( 'SEO Title', 'SEO Title' ),
		'seo_description' => vahpp_t( 'SEO Description', 'SEO Description' ),
		'focus_keyword' => vahpp_t( 'Focus Keyword', 'Focus Keyword' ),
		'image_alt' => vahpp_t( 'ALT зображення', 'Image ALT' ),
		'image_title' => vahpp_t( 'Назва зображення', 'Image title' ),
		'image_caption' => vahpp_t( 'Підпис зображення', 'Image caption' ),
		'image_description' => vahpp_t( 'Опис зображення', 'Image description' ),
	) as $meta_key => $meta_label ) {
		$out[] = array( 'key' => $meta_key, 'label' => $meta_label, 'aliases' => array( strtolower( $meta_key ), strtolower( str_replace( '_', ' ', $meta_key ) ) ) );
	}
	$out[] = array( 'key' => 'meta:custom_key', 'label' => vahpp_t( 'Довільне meta-поле (заголовок CSV: meta:meta_key)', 'Custom meta (CSV header: meta:meta_key)' ), 'aliases' => array( 'custom meta', 'custom meta field' ) );
	$out[]    = array(
		'key'     => '__id',
		'label'   => vahpp_t( 'ID оголошення (для оновлення за ID)', 'Listing ID (for ID update)' ),
		'aliases' => array( 'id', 'listing id', 'post id', 'айді', 'ід' ),
	);
	$out[]    = array(
		'key'     => $sku_key,
		'label'   => $sku_attr
			? ( vahpp_t( 'Атрибут ', 'Attribute ' ) . $sku_attr['label'] . ' (SKU)' )
			: vahpp_t( 'Артикул (SKU)', 'SKU' ),
		'aliases' => array( 'sku', 'артикул', 'artikul', 'articul', 'article', 'vendor code', 'product code', 'код', 'код товару' ),
	);
	$out[]    = array(
		'key'     => '__author',
		'label'   => vahpp_t( 'Користувач (прив’язка до WP-користувача)', 'User (bind to WP user)' ),
		'aliases' => array(
			'користувач', 'ористувач', 'пользователь', 'user', 'wp user', 'wp_user',
			'post_author', 'author_id', 'user_id', 'user_login', 'user_email',
			'власник', 'owner', 'автор оголошення', 'автор запису',
		),
	);
	foreach ( array( 'title', 'category', 'description' ) as $k ) {
		$d = vahpp_field_def( $k );
		if ( ! $d ) {
			continue;
		}
		$al = array( $d['ua'], $d['en'] );
		if ( ! empty( $d['aliases'] ) ) {
			$al = array_merge( $al, $d['aliases'] );
		}
		$out[] = array(
			'key'     => $k,
			'label'   => vahpp_label( $d ),
			'aliases' => array_values( array_unique( array_filter( array_map( 'vahpp_norm', $al ) ) ) ),
		);
	}
	foreach ( vahpp_attr_defs() as $a ) {
		if ( $sku_attr && $a['key'] === $sku_attr['key'] ) {
			continue;
		}
		$out[] = array(
			'key'     => $a['key'],
			'label'   => vahpp_t( 'Атрибут ', 'Attribute ' ) . $a['label'],
			'aliases' => array_values( array_unique( array_filter( array(
				vahpp_norm( 'Атрибут ' . $a['label'] ),
				vahpp_norm( 'Attribute ' . $a['label'] ),
				vahpp_norm( $a['label'] ),
				vahpp_norm( $a['slug'] ),
			) ) ) ),
		);
	}
	$out[] = array(
		'key'     => '__images',
		'label'   => vahpp_t( 'Зображення / Фото (URL або назва файлу)', 'Images (URL or filename)' ),
		'aliases' => array( 'images', 'image', 'фото', 'зображення', 'картинки', 'pictures', 'img', 'фотографії', 'фотографія', 'картинка', 'gallery', 'галерея', 'photo', 'photos', 'изображения', 'обкладинка', 'thumbnail', 'image url', 'image urls' ),
	);
	return $out;
}

function vahpp_csv_extra_aliases() {
	$sku_attr = vahpp_find_sku_attr();
	$sku_key  = $sku_attr ? $sku_attr['key'] : '__sku';
	$m        = array(
		'id'                => '__id',
		'listing id'        => '__id',
		'post id'           => '__id',
		'айді'              => '__id',
		'ід'                => '__id',
		'sku'               => $sku_key,
		'артикул'           => $sku_key,
		'artikul'           => $sku_key,
		'articul'           => $sku_key,
		'article'           => $sku_key,
		'vendor code'       => $sku_key,
		'product code'      => $sku_key,
		'код'               => $sku_key,
		'код товару'        => $sku_key,
		'користувач'        => '__author',
		'ористувач'         => '__author',
		'пользователь'      => '__author',
		'user'              => '__author',
		'wp user'           => '__author',
		'wp_user'           => '__author',
		'post_author'       => '__author',
		'author_id'         => '__author',
		'user_id'           => '__author',
		'user_login'        => '__author',
		'user_email'        => '__author',
		'власник'           => '__author',
		'owner'             => '__author',
		'автор оголошення'  => '__author',
		'автор запису'      => '__author',
		'images'            => '__images',
		'image'             => '__images',
		'фото'              => '__images',
		'зображення'        => '__images',
		'картинки'          => '__images',
		'pictures'          => '__images',
		'img'               => '__images',
		'фотографії'        => '__images',
		'фотографія'        => '__images',
		'картинка'          => '__images',
		'gallery'           => '__images',
		'галерея'           => '__images',
		'photo'             => '__images',
		'photos'            => '__images',
		'изображения'       => '__images',
		'обкладинка'        => '__images',
		'thumbnail'         => '__images',
		'image url'         => '__images',
		'image urls'        => '__images',
	);
	$reserved = array_keys( vahpp_field_map() );
	foreach ( vahpp_attr_defs() as $a ) {
		$m[ vahpp_norm( 'Атрибут ' . $a['label'] ) ]   = $a['key'];
		$m[ vahpp_norm( 'Attribute ' . $a['label'] ) ] = $a['key'];
		$plain  = vahpp_norm( $a['label'] );
		if ( '' !== $plain && ! isset( $m[ $plain ] ) && ! in_array( $plain, $reserved, true ) ) {
			$m[ $plain ] = $a['key'];
		}
		$slug_n = vahpp_norm( $a['slug'] );
		if ( '' !== $slug_n && ! isset( $m[ $slug_n ] ) && ! in_array( $slug_n, $reserved, true ) ) {
			$m[ $slug_n ] = $a['key'];
		}
	}
	return $m;
}

function vahpp_csv_example_rows( $cols ) {
	$u  = wp_get_current_user();
	$ex = array(
		'__id'        => '',
		'__sku'       => 'HP-1001',
		'__author'    => ( $u && ! empty( $u->user_login ) ) ? $u->user_login : 'admin',
		'title'       => 'Продаю велосипед',
		'category'    => 'Транспорт > Велосипеди',
		'description' => 'Майже новий',
		'__images'    => 'https://example.com/photo1.jpg',
	);
	$sku_attr = vahpp_find_sku_attr();
	if ( $sku_attr ) {
		$ex[ $sku_attr['key'] ] = 'HP-1001';
	}
	$row = array();
	foreach ( $cols as $c ) {
		$row[] = isset( $ex[ $c[1] ] ) ? $ex[ $c[1] ] : '';
	}
	return array( $row );
}

function vahpp_term_names_csv( $pid, $tax ) {
	if ( ! $tax || ! taxonomy_exists( $tax ) ) {
		return '';
	}
	$terms = wp_get_object_terms( $pid, $tax, array( 'fields' => 'names' ) );
	if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
		return '';
	}
	return implode( ', ', $terms );
}

function vahpp_listing_image_urls( $pid ) {
	$urls = array();
	if ( has_post_thumbnail( $pid ) ) {
		$u = get_the_post_thumbnail_url( $pid, 'full' );
		if ( $u ) {
			$urls[] = $u;
		}
	}
	$hp_imgs = get_post_meta( $pid, 'hp_images', true );
	if ( is_array( $hp_imgs ) ) {
		foreach ( $hp_imgs as $aid ) {
			$u = wp_get_attachment_url( (int) $aid );
			if ( $u ) {
				$urls[] = $u;
			}
		}
	}
	$children = get_posts( array(
		'post_type'      => 'attachment',
		'post_mime_type' => 'image',
		'post_parent'    => $pid,
		'post_status'    => 'inherit',
		'numberposts'    => 20,
		'orderby'        => 'meta_value_num menu_order ID',
		'meta_key'       => 'hp_sort_order',
		'order'          => 'ASC',
	) );
	if ( is_array( $children ) ) {
		foreach ( $children as $att ) {
			$u = wp_get_attachment_url( $att->ID );
			if ( $u ) {
				$urls[] = $u;
			}
		}
	}
	return array_values( array_unique( array_filter( $urls ) ) );
}

function vahpp_count_export_listings() {
	global $wpdb;
	if ( ! post_type_exists( 'hp_listing' ) ) {
		return 0;
	}
	return (int) $wpdb->get_var(
		"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'hp_listing' AND post_status IN ('publish','draft','pending')"
	);
}

function vahpp_export_row_for_post( $post, $cols, $attrs = null ) {
	if ( null === $attrs ) {
		$attrs = vahpp_attr_defs();
	}
	$vals = array(
		'__id'        => (string) $post->ID,
		'__sku'       => vahpp_get_listing_sku( $post->ID ),
		'__author'    => vahpp_format_listing_author( $post->post_author ),
		'title'       => $post->post_title,
		'category'    => vahpp_term_names_csv( $post->ID, 'hp_listing_category' ),
		'description' => $post->post_content,
		'__images'    => implode( ', ', vahpp_listing_image_urls( $post->ID ) ),
	);
	foreach ( $attrs as $a ) {
		$vals[ $a['key'] ] = $a['tax'] ? vahpp_term_names_csv( $post->ID, $a['tax'] ) : (string) get_post_meta( $post->ID, $a['meta'], true );
	}
	$row = array();
	foreach ( $cols as $c ) {
		$v     = isset( $vals[ $c[1] ] ) ? $vals[ $c[1] ] : '';
		$row[] = is_string( $v ) && preg_match( '/^[=+\-@]/', $v ) ? "'" . $v : $v;
	}
	return $row;
}

function vahpp_csv_export_rows( $cols, $limit = -1, $offset = 0 ) {
	$rows  = array();
	$attrs = vahpp_attr_defs();
	$args  = array(
		'post_type'        => 'hp_listing',
		'post_status'      => array( 'publish', 'draft', 'pending' ),
		'posts_per_page'   => (int) $limit,
		'offset'           => max( 0, (int) $offset ),
		'orderby'          => 'ID',
		'order'            => 'DESC',
		'no_found_rows'    => true,
		'suppress_filters' => true,
	);
	$posts = get_posts( $args );
	foreach ( $posts as $post ) {
		$rows[] = vahpp_export_row_for_post( $post, $cols, $attrs );
	}
	return $rows;
}

function vahpp_apply_listing_fields( $pid, $d, $custom = array() ) {
	$warn = array();
	// Категорії
	if ( ! empty( $d['category'] ) && taxonomy_exists( 'hp_listing_category' ) ) {
		$tids = array();
		foreach ( array_filter( array_map( 'trim', explode( ',', $d['category'] ) ) ) as $path ) {
			$t = vahpp_term_path( $path, 'hp_listing_category' );
			if ( $t ) {
				$tids[] = $t;
			}
		}
		if ( $tids ) {
			wp_set_object_terms( $pid, $tids, 'hp_listing_category' );
		}
	}

	// Артикул (якщо переданий окремою колонкою __sku)
	if ( ! empty( $d['__sku'] ) ) {
		vahpp_save_listing_sku( $pid, $d['__sku'] );
	}

	// Атрибути зі слів диктовки → поля HivePress
	foreach ( (array) $custom as $cname => $cval ) {
		$ck = vahpp_resolve_attr( $cname );
		if ( $ck ) {
			$d[ $ck ] = isset( $d[ $ck ] ) ? $d[ $ck ] . ', ' . $cval : $cval;
		} else {
			$warn[] = vahpp_t( 'Атрибут не знайдено в HivePress: ', 'Attribute not found in HivePress: ' ) . $cname;
		}
	}

	// Атрибути HivePress
	foreach ( $d as $k => $v ) {
		if ( 0 !== strpos( $k, 'attr:' ) ) {
			continue;
		}
		$a = vahpp_attr_by_key( $k );
		if ( ! $a ) {
			continue;
		}
		if ( $a['tax'] ) {
			$names = array_filter( array_map( 'trim', preg_split( '/[,;]+/u', $v ) ) );
			$tids  = vahpp_term_ids( $names, $a['tax'] );
			if ( $tids ) {
				wp_set_object_terms( $pid, $tids, $a['tax'] );
			}
		} else {
			update_post_meta( $pid, $a['meta'], sanitize_text_field( $v ) );
		}
	}
	return $warn;
}

function vahpp_sanitize_upload_folder( $folder ) {
	$folder = str_replace( '\\', '/', trim( (string) $folder ) );
	$folder = preg_replace( '#^/?(?:wp-content/)?uploads/#i', '', $folder );
	$parts  = array();
	foreach ( explode( '/', $folder ) as $seg ) {
		$seg = trim( (string) $seg );
		if ( '' === $seg || '.' === $seg || '..' === $seg ) {
			continue;
		}
		$seg = preg_replace( '/[\x00-\x1f<>:"|?*]/', '', $seg );
		if ( '' !== $seg ) {
			$parts[] = $seg;
		}
	}
	return implode( '/', $parts );
}

function vahpp_upload_folders() {
	$up = wp_upload_dir();
	if ( empty( $up['basedir'] ) || ! is_dir( $up['basedir'] ) ) {
		return array();
	}
	$basedir = rtrim( str_replace( '\\', '/', $up['basedir'] ), '/' );
	$skip    = array( 'wc-logs', 'woocommerce_uploads', 'hivepress', 'cache', 'tmp', 'backup', 'backups', 'et_temp' );
	$found   = array();
	$lv1     = @scandir( $basedir );
	if ( is_array( $lv1 ) ) {
		foreach ( $lv1 as $d1 ) {
			if ( '.' === $d1 || '..' === $d1 || '.' === $d1[0] ) {
				continue;
			}
			if ( preg_match( '/^\d{4}$/', $d1 ) || in_array( strtolower( $d1 ), $skip, true ) ) {
				continue;
			}
			$p1 = $basedir . '/' . $d1;
			if ( ! is_dir( $p1 ) ) {
				continue;
			}
			$found[] = $d1;
			$lv2     = @scandir( $p1 );
			if ( is_array( $lv2 ) ) {
				foreach ( $lv2 as $d2 ) {
					if ( '.' === $d2 || '..' === $d2 || '.' === $d2[0] || in_array( strtolower( $d2 ), $skip, true ) ) {
						continue;
					}
					if ( is_dir( $p1 . '/' . $d2 ) ) {
						$found[] = $d1 . '/' . $d2;
						if ( count( $found ) >= 80 ) {
							break 2;
						}
					}
				}
			}
			if ( count( $found ) >= 80 ) {
				break;
			}
		}
	}
	natcasesort( $found );
	return array_values( array_unique( $found ) );
}

function vahpp_minimal_image_metadata( $file, $basedir = '' ) {
	$rel = function_exists( '_wp_relative_upload_path' ) ? _wp_relative_upload_path( $file ) : '';
	if ( '' === $rel && '' !== $basedir ) {
		$nf = str_replace( '\\', '/', $file );
		$nb = rtrim( str_replace( '\\', '/', $basedir ), '/' ) . '/';
		if ( 0 === strpos( $nf, $nb ) ) {
			$rel = substr( $nf, strlen( $nb ) );
		}
	}
	if ( '' === $rel ) {
		$rel = wp_basename( $file );
	}
	$size = @getimagesize( $file );
	return array(
		'width'    => ( is_array( $size ) && ! empty( $size[0] ) ) ? (int) $size[0] : 0,
		'height'   => ( is_array( $size ) && ! empty( $size[1] ) ) ? (int) $size[1] : 0,
		'file'     => $rel,
		'filesize' => @is_file( $file ) ? (int) @filesize( $file ) : 0,
		'sizes'    => array(),
	);
}

function vahpp_folder_disk_index( $dir ) {
	static $idx = array();
	$dir = rtrim( str_replace( '\\', '/', (string) $dir ), '/' );
	if ( isset( $idx[ $dir ] ) ) {
		return $idx[ $dir ];
	}
	$exact = array();
	$stem  = array();
	if ( is_dir( $dir ) ) {
		$entries = @scandir( $dir );
		if ( is_array( $entries ) ) {
			foreach ( $entries as $fn ) {
				if ( '.' === $fn || '..' === $fn || '.' === $fn[0] ) {
					continue;
				}
				if ( ! preg_match( '/\.(?:jpe?g|png|gif|webp|avif|bmp)$/i', $fn ) ) {
					continue;
				}
				$full = $dir . '/' . $fn;
				if ( ! is_file( $full ) ) {
					continue;
				}
				$low = function_exists( 'mb_strtolower' ) ? mb_strtolower( $fn, 'UTF-8' ) : strtolower( $fn );
				$exact[ $low ] = $full;
				$is_crop = (bool) preg_match( '/-(?:\d+x\d+|scaled|rotated)\.[a-z0-9]{2,5}$/i', $fn );
				$st = pathinfo( $fn, PATHINFO_FILENAME );
				$st_low = function_exists( 'mb_strtolower' ) ? mb_strtolower( $st, 'UTF-8' ) : strtolower( $st );
				if ( '' !== $st_low && ( ! isset( $stem[ $st_low ] ) || ! $is_crop ) ) {
					if ( ! $is_crop || ! isset( $stem[ $st_low ] ) ) {
						$stem[ $st_low ] = $full;
					}
				}
			}
		}
	}
	$idx[ $dir ] = array( 'exact' => $exact, 'stem' => $stem );
	return $idx[ $dir ];
}

function vahpp_register_disk_attachment( $disk_cand, $pid, $basedir, $no_thumbs ) {
	global $wpdb;
	$disk_cand = str_replace( '\\', '/', (string) $disk_cand );
	$basedir   = rtrim( str_replace( '\\', '/', (string) $basedir ), '/' );
	$rel_disk  = function_exists( '_wp_relative_upload_path' ) ? _wp_relative_upload_path( $disk_cand ) : '';
	if ( '' === $rel_disk && 0 === strpos( $disk_cand, $basedir . '/' ) ) {
		$rel_disk = substr( $disk_cand, strlen( $basedir ) + 1 );
	}
	if ( '' !== $rel_disk ) {
		$eid = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type = 'attachment' AND p.post_status != 'trash' AND pm.meta_key = '_wp_attached_file' AND pm.meta_value = %s ORDER BY p.ID DESC LIMIT 1",
				$rel_disk
			)
		);
		if ( $eid > 0 ) {
			return $eid;
		}
	}
	$ft  = wp_check_filetype( $disk_cand, null );
	$aid = wp_insert_attachment(
		array(
			'post_mime_type' => ! empty( $ft['type'] ) ? $ft['type'] : 'image/jpeg',
			'post_title'     => sanitize_text_field( pathinfo( $disk_cand, PATHINFO_FILENAME ) ),
			'post_status'    => 'inherit',
		),
		$disk_cand,
		absint( $pid )
	);
	if ( $aid && ! is_wp_error( $aid ) ) {
		if ( $no_thumbs ) {
			wp_update_attachment_metadata( $aid, vahpp_minimal_image_metadata( $disk_cand, $basedir ) );
		} else {
			require_once ABSPATH . 'wp-admin/includes/image.php';
			wp_update_attachment_metadata( $aid, wp_generate_attachment_metadata( $aid, $disk_cand ) );
		}
		return (int) $aid;
	}
	return 0;
}

function vahpp_find_existing_attachment( $ref, $pid = 0, $img_opts = array() ) {
	static $cache = array();
	$raw = trim( (string) $ref, " \t\n\r\0\x0B\"'" );
	if ( '' === $raw ) {
		return 0;
	}
	$img_folder = ! empty( $img_opts['folder'] ) ? vahpp_sanitize_upload_folder( $img_opts['folder'] ) : '';
	$no_thumbs  = ! empty( $img_opts['no_thumbs'] );
	$ckey       = $img_folder . '|' . ( $no_thumbs ? '1' : '0' ) . '|' . $raw;
	if ( isset( $cache[ $ckey ] ) ) {
		return $cache[ $ckey ];
	}
	global $wpdb;

	// 1. Числовий ID вкладення
	if ( ctype_digit( $raw ) ) {
		$cand_id = absint( $raw );
		$att     = $cand_id ? get_post( $cand_id ) : null;
		if ( $att && 'attachment' === $att->post_type && 'trash' !== $att->post_status ) {
			$cache[ $ckey ] = $cand_id;
			return $cand_id;
		}
	}

	$no_q = preg_replace( '/[?#].*$/', '', $raw );
	$dec  = rawurldecode( $no_q );

	// 2. Пошук через attachment_url_to_postid (разом з варіантами http/https і www)
	if ( preg_match( '#^https?://#i', $no_q ) ) {
		$url_cands = array( $no_q );
		if ( $dec !== $no_q ) {
			$url_cands[] = $dec;
		}
		$flipped = ( 0 === stripos( $no_q, 'https://' ) )
			? preg_replace( '#^https://#i', 'http://', $no_q )
			: preg_replace( '#^http://#i', 'https://', $no_q );
		$url_cands[] = $flipped;
		foreach ( $url_cands as $uc ) {
			$eid = (int) attachment_url_to_postid( $uc );
			if ( $eid > 0 ) {
				$cache[ $ckey ] = $eid;
				return $eid;
			}
		}
	}

	// 3. Відносний шлях в uploads, вибрана папка фото або витяг після /uploads/
	$base      = wp_basename( $no_q );
	$base_dec  = wp_basename( $dec );
	$lower_dec = function_exists( 'mb_strtolower' ) ? mb_strtolower( $base_dec, 'UTF-8' ) : strtolower( $base_dec );
	$rel_cands = array();
	if ( preg_match( '#/wp-content/uploads/(.+)$#i', $no_q, $um ) || preg_match( '#/uploads/(.+)$#i', $no_q, $um ) ) {
		$rel_cands[] = ltrim( $um[1], '/' );
		$rel_cands[] = ltrim( rawurldecode( $um[1] ), '/' );
	} elseif ( ! preg_match( '#^https?://#i', $no_q ) && false !== strpos( $no_q, '/' ) ) {
		$trimmed_rel = ltrim( preg_replace( '#^/?wp-content/uploads/#i', '', $no_q ), '/' );
		if ( '' !== $trimmed_rel ) {
			$rel_cands[] = $trimmed_rel;
			$rel_cands[] = rawurldecode( $trimmed_rel );
		}
	}
	if ( '' !== $img_folder ) {
		foreach ( array( $base_dec, $base, sanitize_file_name( $base_dec ), $lower_dec ) as $fb ) {
			if ( '' !== $fb ) {
				$rel_cands[] = $img_folder . '/' . ltrim( $fb, '/' );
			}
		}
	}
	$rel_cands = array_values( array_unique( array_filter( $rel_cands ) ) );
	foreach ( $rel_cands as $rel ) {
		$eid = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type = 'attachment' AND p.post_status != 'trash' AND pm.meta_key = '_wp_attached_file' AND pm.meta_value = %s ORDER BY p.ID DESC LIMIT 1",
				$rel
			)
		);
		if ( $eid > 0 ) {
			$cache[ $ckey ] = $eid;
			return $eid;
		}
	}

	$fn_cands = array();
	foreach ( array( $base, $base_dec, sanitize_file_name( $base_dec ), $lower_dec ) as $bc ) {
		if ( '' !== $bc && ! in_array( $bc, $fn_cands, true ) ) {
			$fn_cands[] = $bc;
		}
		$unscaled = preg_replace( '/-(?:scaled|rotated|e\d+|\d+x\d+)(\.[a-z0-9]{2,5})$/i', '$1', $bc );
		if ( $unscaled && $unscaled !== $bc && ! in_array( $unscaled, $fn_cands, true ) ) {
			$fn_cands[] = $unscaled;
		}
	}
	$stem    = pathinfo( $base_dec, PATHINFO_FILENAME );
	$up      = wp_upload_dir();
	$basedir = ! empty( $up['basedir'] ) ? rtrim( str_replace( '\\', '/', $up['basedir'] ), '/' ) : '';

	// 3b. Пріоритет вибраної папки фото на диску (наприклад uploads/books/), щоб уникнути старих дублів у Медіатеці
	if ( '' !== $basedir && '' !== $img_folder ) {
		$disk_cand = '';
		foreach ( $rel_cands as $rel ) {
			if ( 0 === strpos( $rel, $img_folder . '/' ) ) {
				$try = $basedir . '/' . ltrim( $rel, '/' );
				if ( file_exists( $try ) && is_file( $try ) ) {
					$disk_cand = $try;
					break;
				}
			}
		}
		if ( '' === $disk_cand ) {
			$fidx = vahpp_folder_disk_index( $basedir . '/' . $img_folder );
			foreach ( $fn_cands as $fn ) {
				$fn_low = function_exists( 'mb_strtolower' ) ? mb_strtolower( $fn, 'UTF-8' ) : strtolower( $fn );
				if ( isset( $fidx['exact'][ $fn_low ] ) ) {
					$disk_cand = $fidx['exact'][ $fn_low ];
					break;
				}
			}
			if ( '' === $disk_cand && '' !== $stem ) {
				$stem_low = function_exists( 'mb_strtolower' ) ? mb_strtolower( $stem, 'UTF-8' ) : strtolower( $stem );
				$slug_low = strtolower( sanitize_title( $stem ) );
				if ( isset( $fidx['stem'][ $stem_low ] ) ) {
					$disk_cand = $fidx['stem'][ $stem_low ];
				} elseif ( isset( $fidx['stem'][ $slug_low ] ) ) {
					$disk_cand = $fidx['stem'][ $slug_low ];
				}
			}
		}
		if ( '' !== $disk_cand ) {
			$reg_id = vahpp_register_disk_attachment( $disk_cand, $pid, $basedir, $no_thumbs );
			if ( $reg_id > 0 ) {
				$cache[ $ckey ] = $reg_id;
				return $reg_id;
			}
		}
	}

	// 4. Пошук у Медіатеці за назвою файлу (_wp_attached_file / guid / -scaled / slug / post_title)
	foreach ( $fn_cands as $fn ) {
		$like_tail = '%/' . $wpdb->esc_like( $fn );
		$eid       = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type = 'attachment' AND p.post_status != 'trash' AND pm.meta_key = '_wp_attached_file' AND (pm.meta_value = %s OR pm.meta_value LIKE %s) ORDER BY p.ID DESC LIMIT 1",
				$fn,
				$like_tail
			)
		);
		if ( $eid > 0 ) {
			$cache[ $ckey ] = $eid;
			return $eid;
		}
		// Спроба -scaled варіанту в базі
		if ( preg_match( '/^(.+)(\.[a-z0-9]{2,5})$/i', $fn, $em ) ) {
			$scaled_fn   = $em[1] . '-scaled' . $em[2];
			$scaled_tail = '%/' . $wpdb->esc_like( $scaled_fn );
			$eid         = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type = 'attachment' AND p.post_status != 'trash' AND pm.meta_key = '_wp_attached_file' AND (pm.meta_value = %s OR pm.meta_value LIKE %s) ORDER BY p.ID DESC LIMIT 1",
					$scaled_fn,
					$scaled_tail
				)
			);
			if ( $eid > 0 ) {
				$cache[ $ckey ] = $eid;
				return $eid;
			}
		}
		// Точний пошук по guid
		$eid = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status != 'trash' AND guid LIKE %s ORDER BY ID DESC LIMIT 1",
				$like_tail
			)
		);
		if ( $eid > 0 ) {
			$cache[ $ckey ] = $eid;
			return $eid;
		}
	}

	// 5. Пошук за назвою без розширення (post_name / post_title або файл з будь-яким розширенням)
	if ( '' !== $stem && strlen( $stem ) >= 2 ) {
		$slug_stem = sanitize_title( $stem );
		$eid       = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status != 'trash' AND post_mime_type LIKE 'image/%%' AND (post_name = %s OR post_title = %s OR post_title = %s) ORDER BY ID DESC LIMIT 1",
				$slug_stem,
				$stem,
				$base_dec
			)
		);
		if ( $eid > 0 ) {
			$cache[ $ckey ] = $eid;
			return $eid;
		}
		if ( false === strpos( $base_dec, '.' ) ) {
			$eid = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type = 'attachment' AND p.post_status != 'trash' AND p.post_mime_type LIKE 'image/%%' AND pm.meta_key = '_wp_attached_file' AND (pm.meta_value LIKE %s OR pm.meta_value LIKE %s) ORDER BY p.ID DESC LIMIT 1",
					$wpdb->esc_like( $stem ) . '.%',
					'%/' . $wpdb->esc_like( $stem ) . '.%'
				)
			);
			if ( $eid > 0 ) {
				$cache[ $ckey ] = $eid;
				return $eid;
			}
		}
	}

	// 6. Якщо файл фізично лежить у wp-content/uploads/ (за відносним шляхом або в корені uploads), але ще не зареєстрований — реєструємо без дублів
	if ( '' !== $basedir ) {
		$disk_cand = '';
		foreach ( $rel_cands as $rel ) {
			$try = $basedir . '/' . ltrim( $rel, '/' );
			if ( file_exists( $try ) && is_file( $try ) ) {
				$disk_cand = $try;
				break;
			}
		}
		if ( '' === $disk_cand && ! preg_match( '#^https?://#i', $no_q ) ) {
			foreach ( $fn_cands as $fn ) {
				$try = $basedir . '/' . ltrim( $fn, '/' );
				if ( file_exists( $try ) && is_file( $try ) ) {
					$disk_cand = $try;
					break;
				}
			}
		}
		if ( '' !== $disk_cand ) {
			$reg_id = vahpp_register_disk_attachment( $disk_cand, $pid, $basedir, $no_thumbs );
			if ( $reg_id > 0 ) {
				$cache[ $ckey ] = $reg_id;
				return $reg_id;
			}
		}
	}

	$cache[ $ckey ] = 0;
	return 0;
}

function vahpp_bind_attachment_to_listing( $pid, $aid ) {
	$pid = absint( $pid );
	$aid = absint( $aid );
	if ( ! $pid || ! $aid ) {
		return 0;
	}
	$att = get_post( $aid );
	if ( ! $att || 'attachment' !== $att->post_type ) {
		return 0;
	}
	$parent = (int) $att->post_parent;
	if ( 0 === $parent || $parent === $pid ) {
		if ( $parent !== $pid ) {
			wp_update_post( array( 'ID' => $aid, 'post_parent' => $pid ) );
		}
		return $aid;
	}
	// Якщо фото вже привʼязане до іншого оголошення — створюємо легкий запис вкладення на той самий файл без дублювання на диску
	$file = get_attached_file( $aid );
	if ( $file && file_exists( $file ) ) {
		$clone_id = wp_insert_attachment(
			array(
				'post_mime_type' => $att->post_mime_type ? $att->post_mime_type : 'image/jpeg',
				'post_title'     => get_the_title( $pid ) ? get_the_title( $pid ) : $att->post_title,
				'post_status'    => 'inherit',
				'guid'           => $att->guid,
			),
			$file,
			$pid
		);
		if ( $clone_id && ! is_wp_error( $clone_id ) ) {
			$meta = wp_get_attachment_metadata( $aid );
			if ( is_array( $meta ) && ! empty( $meta ) ) {
				wp_update_attachment_metadata( $clone_id, $meta );
			}
			return (int) $clone_id;
		}
	}
	return $aid;
}

function vahpp_apply_listing_images( $pid, $aids ) {
	$pid   = absint( $pid );
	$bound = array();
	foreach ( array_values( array_unique( array_filter( array_map( 'absint', (array) $aids ) ) ) ) as $aid ) {
		$b = vahpp_bind_attachment_to_listing( $pid, $aid );
		if ( $b > 0 ) {
			$bound[] = $b;
		}
	}
	if ( ! $bound ) {
		return array();
	}
	set_post_thumbnail( $pid, $bound[0] );
	update_post_meta( $pid, 'hp_images', $bound );
	foreach ( $bound as $i => $aid ) {
		update_post_meta( $aid, 'hp_parent_model', 'listing' );
		update_post_meta( $aid, 'hp_parent_field', 'images' );
		update_post_meta( $aid, 'hp_sort_order', $i );
	}
	clean_post_cache( $pid );
	return $bound;
}

function vahpp_resolve_or_sideload_images( $pid, $urls, &$warnings = null, $img_opts = array() ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$img_folder = ! empty( $img_opts['folder'] ) ? vahpp_sanitize_upload_folder( $img_opts['folder'] ) : '';
	$no_thumbs  = ! empty( $img_opts['no_thumbs'] );
	$ids        = array();
	$pending_dl = array();

	foreach ( array_slice( (array) $urls, 0, 10 ) as $ref ) {
		$ref = trim( (string) $ref );
		if ( '' === $ref ) {
			continue;
		}
		$existing = vahpp_find_existing_attachment( $ref, $pid, $img_opts );
		if ( $existing > 0 ) {
			$ids[] = (int) $existing;
			continue;
		}
		if ( preg_match( '#^https?://#i', $ref ) ) {
			$pending_dl[] = $ref;
		} elseif ( is_array( $warnings ) ) {
			$warnings[] = vahpp_t( 'Фото не знайдено на сайті: ', 'Image not found on site: ' ) . $ref;
		}
	}

	if ( $pending_dl ) {
		$dir_cb = null;
		if ( '' !== $img_folder ) {
			$dir_cb = function ( $dirs ) use ( $img_folder ) {
				$sub = '/' . $img_folder;
				$dirs['subdir'] = $sub;
				$dirs['path']   = rtrim( $dirs['basedir'], '/\\' ) . $sub;
				$dirs['url']    = rtrim( $dirs['baseurl'], '/' ) . $sub;
				wp_mkdir_p( $dirs['path'] );
				return $dirs;
			};
			add_filter( 'upload_dir', $dir_cb );
		}
		if ( $no_thumbs ) {
			add_filter( 'intermediate_image_sizes_advanced', '__return_empty_array', 999 );
			add_filter( 'fallback_intermediate_image_sizes', '__return_empty_array', 999 );
			add_filter( 'big_image_size_threshold', '__return_false', 999 );
		}
		try {
			foreach ( $pending_dl as $ref ) {
				$url = esc_url_raw( $ref );
				$id  = $url ? media_sideload_image( $url, $pid, null, 'id' ) : new WP_Error( 'bad_url', 'Invalid URL' );
				if ( ! is_wp_error( $id ) && $id ) {
					$ids[] = (int) $id;
				} elseif ( is_array( $warnings ) ) {
					$warnings[] = vahpp_t( 'Не вдалося завантажити фото: ', 'Could not load image: ' ) . $ref . ( is_wp_error( $id ) ? ' (' . $id->get_error_message() . ')' : '' );
				}
			}
		} finally {
			if ( $dir_cb ) {
				remove_filter( 'upload_dir', $dir_cb );
			}
			if ( $no_thumbs ) {
				remove_filter( 'intermediate_image_sizes_advanced', '__return_empty_array', 999 );
				remove_filter( 'fallback_intermediate_image_sizes', '__return_empty_array', 999 );
				remove_filter( 'big_image_size_threshold', '__return_false', 999 );
			}
		}
	}
	return $ids;
}

/* ---------------------------- СТВОРЕННЯ ТА ОНОВЛЕННЯ ОГОЛОШЕННЯ ---------------------------- */
/**
 * Apply SEO metadata and safe custom CSV meta mappings to a HivePress listing.
 * CSV headers may use "meta:your_meta_key" for any non-reserved custom field.
 */
function vahpp_apply_seo_and_custom_meta( $post_id, $data ) {
	$post_id = absint( $post_id );
	if ( ! $post_id || ! is_array( $data ) ) return;
	$seo = array(
		'seo_title'       => array( 'rank_math_title', '_yoast_wpseo_title' ),
		'seo_description' => array( 'rank_math_description', '_yoast_wpseo_metadesc' ),
		'focus_keyword'   => array( 'rank_math_focus_keyword', '_yoast_wpseo_focuskw' ),
	);
	foreach ( $seo as $field => $keys ) {
		if ( ! isset( $data[ $field ] ) || '' === trim( (string) $data[ $field ] ) ) continue;
		foreach ( $keys as $key ) update_post_meta( $post_id, $key, sanitize_text_field( $data[ $field ] ) );
	}
	foreach ( $data as $field => $value ) {
		if ( 0 !== strpos( (string) $field, 'meta:' ) || '' === trim( (string) $value ) ) continue;
		$key = sanitize_key( substr( (string) $field, 5 ) );
		if ( '' === $key || preg_match( '/^(?:_wp_|_edit_|_thumbnail_id$|hp_|_hp_)/', $key ) ) continue;
		update_post_meta( $post_id, $key, sanitize_textarea_field( (string) $value ) );
	}
	$image_id = (int) get_post_thumbnail_id( $post_id );
	if ( $image_id ) {
		$attachment_update = array( 'ID' => $image_id );
		if ( ! empty( $data['image_title'] ) ) $attachment_update['post_title'] = sanitize_text_field( $data['image_title'] );
		if ( ! empty( $data['image_caption'] ) ) $attachment_update['post_excerpt'] = sanitize_text_field( $data['image_caption'] );
		if ( ! empty( $data['image_description'] ) ) $attachment_update['post_content'] = sanitize_textarea_field( $data['image_description'] );
		if ( count( $attachment_update ) > 1 ) wp_update_post( $attachment_update );
		if ( ! empty( $data['image_alt'] ) ) update_post_meta( $image_id, '_wp_attachment_image_alt', sanitize_text_field( $data['image_alt'] ) );
	}
}

function vahpp_create_item( $p, $imgs = array(), $urls = array(), $img_opts = array() ) {
	if ( ! post_type_exists( 'hp_listing' ) ) {
		return new WP_Error( 'hp', vahpp_t( 'HivePress не активний', 'HivePress is not active' ) );
	}
	$d = $p['data'];
	if ( empty( $d['title'] ) ) {
		return new WP_Error( 'title', vahpp_t( 'Вкажіть заголовок (маяк «Заголовок»)', 'Enter the title (beacon “Title”)' ) );
	}

	$author_warn = array();
	$author_id   = get_current_user_id();
	if ( isset( $d['__author'] ) && '' !== trim( (string) $d['__author'] ) ) {
		$resolved = vahpp_resolve_user_id( $d['__author'] );
		if ( $resolved > 0 ) {
			$author_id = $resolved;
		} else {
			$author_warn[] = vahpp_t( 'Користувача не знайдено (призначено поточного): ', 'User not found (assigned current): ' ) . sanitize_text_field( $d['__author'] );
		}
	}

	$post_arr = array(
		'post_type'    => 'hp_listing',
		'post_title'   => sanitize_text_field( $d['title'] ),
		'post_content' => isset( $d['description'] ) ? wp_kses_post( $d['description'] ) : '',
		'post_status'  => '1' === get_option( 'vahp_draft', '0' ) ? 'draft' : 'publish',
		'post_author'  => $author_id,
	);
	$vendor_id = vahpp_find_vendor_post_id( $author_id );
	if ( $vendor_id > 0 ) {
		$post_arr['post_parent'] = $vendor_id;
	}

	$pid = wp_insert_post( $post_arr, true );
	if ( is_wp_error( $pid ) || ! $pid ) {
		return new WP_Error( 'save', vahpp_t( 'Не вдалося створити оголошення', 'Could not create the listing' ) );
	}

	$img_warn = array();
	$warn     = array_merge( $author_warn, vahpp_apply_listing_fields( $pid, $d, isset( $p['custom'] ) ? $p['custom'] : array() ) );

	// Фото (включаючи наявні в медіатеці + привʼязку до HivePress)
	$aids = array_merge( vahpp_save_images( $pid, $imgs ), vahpp_resolve_or_sideload_images( $pid, $urls, $img_warn, $img_opts ) );
	if ( $aids ) {
		vahpp_apply_listing_images( $pid, $aids );
	}
	if ( $img_warn ) {
		$warn = array_merge( $warn, $img_warn );
	}

	vahpp_apply_seo_and_custom_meta( $pid, $d );
	return array( 'id' => $pid, 'title' => get_the_title( $pid ), 'edit' => get_edit_post_link( $pid, 'raw' ), 'variations' => 0, 'warnings' => $warn );
}

function vahpp_update_item( $pid, $p, $urls = array(), $img_opts = array() ) {
	if ( ! post_type_exists( 'hp_listing' ) ) {
		return new WP_Error( 'hp', vahpp_t( 'HivePress не активний', 'HivePress is not active' ) );
	}
	$pid  = absint( $pid );
	$post = $pid ? get_post( $pid ) : null;
	if ( ! $post || 'hp_listing' !== $post->post_type || 'trash' === $post->post_status ) {
		return new WP_Error( 'not_found', vahpp_t( 'Оголошення не знайдено', 'Listing not found' ) );
	}
	$d           = $p['data'];
	$update_arr  = array( 'ID' => $pid );
	$need_post   = false;
	$author_warn = array();
	if ( ! empty( $d['title'] ) ) {
		$update_arr['post_title'] = sanitize_text_field( $d['title'] );
		$need_post                = true;
	}
	if ( isset( $d['description'] ) && '' !== $d['description'] ) {
		$update_arr['post_content'] = wp_kses_post( $d['description'] );
		$need_post                  = true;
	}
	if ( isset( $d['__author'] ) && '' !== trim( (string) $d['__author'] ) ) {
		$resolved = vahpp_resolve_user_id( $d['__author'] );
		if ( $resolved > 0 ) {
			if ( (int) $post->post_author !== $resolved ) {
				$update_arr['post_author'] = $resolved;
				$need_post                 = true;
			}
			$vendor_id = vahpp_find_vendor_post_id( $resolved );
			if ( $vendor_id > 0 && (int) $post->post_parent !== $vendor_id ) {
				$update_arr['post_parent'] = $vendor_id;
				$need_post                 = true;
			}
		} else {
			$author_warn[] = vahpp_t( 'Користувача не знайдено (автора збережено): ', 'User not found (author kept): ' ) . sanitize_text_field( $d['__author'] );
		}
	}
	if ( $need_post ) {
		$upd = wp_update_post( $update_arr, true );
		if ( is_wp_error( $upd ) ) {
			return $upd;
		}
	}

	$img_warn = array();
	$warn     = array_merge( $author_warn, vahpp_apply_listing_fields( $pid, $d, isset( $p['custom'] ) ? $p['custom'] : array() ) );

	// Оновлюємо фото (URL, відносні шляхи, ID або назви файлів із медіатеки)
	if ( ! empty( $urls ) ) {
		$clean_refs = array_values( array_filter( array_map( function ( $u ) {
			return trim( (string) $u, " \t\n\r\0\x0B\"'" );
		}, (array) $urls ) ) );
		if ( $clean_refs ) {
			$cur_urls = vahpp_listing_image_urls( $pid );
			if ( $clean_refs !== $cur_urls ) {
				$aids = vahpp_resolve_or_sideload_images( $pid, $clean_refs, $img_warn, $img_opts );
				if ( $aids ) {
					vahpp_apply_listing_images( $pid, $aids );
				}
			}
		}
	}
	if ( $img_warn ) {
		$warn = array_merge( $warn, $img_warn );
	}

	vahpp_apply_seo_and_custom_meta( $pid, $d );
	return array( 'id' => $pid, 'title' => get_the_title( $pid ), 'edit' => get_edit_post_link( $pid, 'raw' ), 'updated' => true, 'warnings' => $warn );
}
