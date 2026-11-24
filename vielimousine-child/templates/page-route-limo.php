<?php
/**
 * The template for displaying `Page Tuyến Xe`
 * Template Name: Page Tuyến Xe
 * Template Post Type: page
 *
 * @author Vie
 */
use HD\Helper;
\defined( 'ABSPATH' ) || die;

// header
get_header();

if ( have_posts() ) {
	the_post();
}

if ( post_password_required() ) {
	echo get_the_password_form();
	get_footer();

	return;
}

$escHtml = static fn( string $value ): string => function_exists( 'esc_html' )
	? esc_html( $value )
	: htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' );
$escAttr = static fn( string $value ): string => function_exists( 'esc_attr' )
	? esc_attr( $value )
	: htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' );
$escUrl = static function ( string $value ): string {
	if ( function_exists( 'esc_url' ) ) {
		return esc_url( $value );
	}
	$trimmed = trim( $value );
	if ( $trimmed === '' || preg_match( '/^\s*(javascript|data|vbscript):/i', $trimmed ) ) {
		return '';
	}
	return htmlspecialchars( $trimmed, ENT_QUOTES, 'UTF-8' );
};
$ksesPost = static fn( string $value ): string => function_exists( 'wp_kses_post' )
	? wp_kses_post( $value )
	: htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' );

$ACF = \HD\Helper::getFields( get_the_ID() );
$route_flexible_top = ! empty( $ACF['route_flexible_top'] ) ? (array) $ACF['route_flexible_top'] : false;
$route_flexible_content = ! empty( $ACF['route_flexible_content'] ) ? (array) $ACF['route_flexible_content'] : false;
if ( $route_flexible_top ) {
	foreach ( $route_flexible_top as $section ) {
		$acf_fc_layout = $section['acf_fc_layout'] ?? '';
		if ( $acf_fc_layout ) {
			\HD\Helper::blockTemplate( 'template-parts/route-limo/' . $acf_fc_layout, $section );
		}
	}
} else {
	\HD\Helper::blockTemplate( 'template-blocks/static-page' );
}
?>
<div class="route-primary">
    <div class="container">
        <div class="main-wrapper flex flex-x">
            <div class="cell cell-content">
                <?php
				if ( $route_flexible_content ) {
					foreach ( $route_flexible_content as $section_content ) {
						$acf_fc_layout = $section_content['acf_fc_layout'] ?? '';
						if ( $acf_fc_layout ) {
							\HD\Helper::blockTemplate( 'template-parts/route-limo/' . $acf_fc_layout, $section_content );
						}
					}
				} else {
					\HD\Helper::blockTemplate( 'template-blocks/static-page' );
				} ?>
            </div>
            <aside class="cell cell-sidebar">
                <?php
				// reviews
				$list_reviews = get_field('list_reviews','option');
				// form
				$sider_title_form = get_field('sider_title_form','option');
				$sider_desc_form = get_field('sider_desc_form','option');
				$sider_sl_form = get_field('sider_sl_form','option');
				// banner promotion
				$banner_promotion = get_field('lists_banner_promotion','option');
				$lists_banner_promotion = get_field('lists_banner_promotion');
				if($list_reviews){
					echo '<div class="sidebar-reviews section-padding">';
					echo '<div class="wrapper">';
						foreach($list_reviews as $val){
							$review_link = !empty($val['link_reviews']) ? $escUrl((string) $val['link_reviews']) : '';
							$review_name = !empty($val['name']) ? $escHtml((string) $val['name']) : '';
							$review_job  = !empty($val['job']) ? $escHtml((string) $val['job']) : '';
							$review_cmt  = !empty($val['cmt']) ? $ksesPost((string) $val['cmt']) : '';
						?>
                <div class="item">
                    <div class="top">
                        <?php if($review_link !== ''){
										echo '<a href="'. $review_link .'" class="link" target="_blank" rel="noopener noreferrer">';
									} ?>
                        <?php if($review_name !== ''){
										echo '<span class="name">'. $review_name .'</span>';
									} ?>
                        <?php if($review_job !== ''){
										echo '<span class="job">'. $review_job .'</span>';
									} ?>
                        <?php if($review_link !== ''){ echo '</a>'; } ?>
                    </div>
                    <div class="rating">
                        <i class="fa-solid fa-star"></i>
                        <i class="fa-solid fa-star"></i>
                        <i class="fa-solid fa-star"></i>
                        <i class="fa-solid fa-star"></i>
                        <i class="fa-solid fa-star"></i>
                    </div>
                    <?php if($review_cmt !== ''){
									echo '<div class="cmt">'. $review_cmt .'</div>';
								} ?>
                </div>
                <?php }
					echo '</div>';
					echo '</div>';
				} ?>
                <div class="sidebar-sticky">
                    <!-- <div class="sidebar-form" id="dang-ky-nhanh">
						<div class="wrapper">
							<div class="group-heading text-center">
								<p class="title-form heading-title"><?php //echo $sider_title_form; ?></p>
								<div class="desc"><?php //echo $sider_desc_form; ?></div>
							</div>
							<?php //echo do_shortcode('[contact-form-7 id="' . esc_attr($sider_sl_form) . '"]'); ?>
						</div>
					</div> -->
                    <?php if($lists_banner_promotion){ ?>
                    <div class="sidebar-banner">
                        <ul class="wrapper">
                            <?php foreach($lists_banner_promotion as $val){
									echo '<li class="item">';
									$raw_link = $val['link'] ?? '';
									$link = $raw_link !== '' ? $escUrl((string) $raw_link) : '';
									$banner_img = $escUrl((string) ($val['banner'] ?? ''));
									if ($link !== '') {
										echo '<a href="'. $link .'" class="block" target="_blank" rel="noopener noreferrer">';
										echo '<img src="'. $banner_img .'">';
										echo '</a>';
									} else {
										echo '<span class="block">';
										echo '<img src="'. $banner_img .'">';
										echo '</span>';
									}
									echo '</li>';
								} ?>
                        </ul>
                    </div>
                    <?php } ?>
                </div>

                <?php //HD\Helper::blockTemplate( 'template-parts/route-limo/route_form' ); ?>
            </aside>
        </div>
    </div>

    <?php
		$title_faq = Helper::getField( 'title_faq' );
		$lists_faq = Helper::getField( 'lists_faq' );
		if($lists_faq){ ?>
    <section class="section section-faq section-padding relative" id="chinh-sach-huy-ve">
        <div class="container">
            <?php if($title_faq){
						echo '<div class="heading-group text-center">';
						echo '<h2 class="heading-title">'. $escHtml((string) $title_faq) .'</h2>';
						echo '<img src="'. $escUrl(get_template_directory_uri() . '/resources/img/line-title-vie.png') .'">';
						echo '</div>';
					} ?>
            <ul class="lists-faq">
                <?php foreach($lists_faq as $val){ ?>
                <li class="toggle-item">
                    <div class="tab-title">
                        <button type="button" class="title" aria-expanded="false" style="background:transparent;border:0;padding:0;font:inherit;color:inherit;text-align:inherit;width:100%;cursor:pointer;"><?php echo $escHtml((string) ($val['question'] ?? '')); ?></button>
                    </div>
                    <div class="tab-content">
                        <div class="content"><?php echo $ksesPost((string) ($val['answer'] ?? '')); ?></div>
                    </div>
                </li>
                <?php } ?>
            </ul>
        </div>
    </section>
    <?php }
	?>

    <?php
		$banner_route = get_field('general_banner_route','option');
		$link_general_banner = get_field('link_general_banner','option');
		if($banner_route){
			echo '<div class="banner-general-route section-padding">';
			echo '<div class="container">';
			echo '<a href="'. $escUrl((string) $link_general_banner) .'" class="block">';
			echo '<img src="'. $escUrl((string) $banner_route) .'">';
			echo '</a>';
			echo '</div>';
			echo '</div>';
		}
	?>

    <?php
		$title_exp = Helper::getField('title_exp','option');
		$list_exp = Helper::getField('list_exp','option');
		if($list_exp){
			echo '<div class="section-route-experience section-padding">';
			echo '<div class="container">';
			if($title_exp){
				echo '<h2 class="heading-title text-center">'. $escHtml((string) $title_exp) .'</h2>';
			}
			echo '<ul class="wrapper">';
			foreach($list_exp as $val){
				echo '<li class="item flex">';
				echo '<div class="cover">';
				echo '<span class="scale res ar-1-1">';
				echo '<img src="'. $escUrl((string) ($val['img'] ?? '')) .'">';
				echo '</span>';
				echo '</div>';
				echo '<div class="content text-center flex align-center">';
				echo '<h3 class="title">'. $escHtml((string) ($val['title'] ?? '')) .'</h3>';
				echo '<div class="desc">'. $ksesPost((string) ($val['content'] ?? '')) .'</div>';
				$exp_btn_link = !empty($val['btn_link']) ? $escUrl((string) $val['btn_link']) : '';
				if($exp_btn_link !== ''){
					echo '<a href="'. $exp_btn_link .'" class="btn-main">Tìm hiểu thêm</a>';
				}
				echo '</div>';
				echo '</li>';
			}
			echo '</ul>';
			echo '</div>';
			echo '</div>';
		}
	?>

    <?php
		$title_tips = get_field('title_tips');
		$list_tips = get_field('list_tips');
		if($list_tips){
			echo '<div class="section-route-experience route-tips section-padding">';
			echo '<div class="container">';
			if($title_tips){
				echo '<h2 class="heading-title text-center">'. $escHtml((string) $title_tips) .'</h2>';
			}
			echo '<ul class="wrapper">';
			$i = 0;
			foreach($list_tips as $val){
				$i++ ?>
    <li class="item flex">
        <div class="cover relative">
            <?php if (!empty($val['gallery'])): ?>
            <span class="block scale res ar-1-1 bg-icon">
                <img src="<?php echo $escUrl((string) ($val['img'] ?? '')); ?>" alt="img">
            </span>
            <?php foreach ($val['gallery'] as $index => $gallery): ?>
            <?php $safe_gallery = $escUrl((string) $gallery); ?>
            <?php if ($index === 0): ?>
            <a href="<?php echo $safe_gallery; ?>" class="block relative thumb-first"
                data-fancybox="gallery-<?php echo (int) $i; ?>">
                <span class="scale res ar-1-1">
                    <img src="<?php echo $safe_gallery; ?>" alt="">
                </span>
            </a>
            <?php else: ?>
            <a href="<?php echo $safe_gallery; ?>" data-fancybox="gallery-<?php echo (int) $i; ?>" style="display:none;">
                <img src="<?php echo $safe_gallery; ?>" alt="">
            </a>
            <?php endif; ?>
            <?php endforeach; ?>
            <?php else: ?>
            <span class="scale res ar-1-1">
                <img src="<?php echo $escUrl((string) ($val['img'] ?? '')); ?>" alt="img">
            </span>
            <?php endif; ?>
        </div>


        <!-- <div class="cover">
						<span class="scale res ar-1-1">
							<img src="<?php echo $escUrl((string) ($val['img'] ?? '')); ?>">
						</span>

						<?php if(!empty($val['gallery'])){
							echo '<div class="cover-gallery">';
							foreach($val['gallery'] as $gallery){ ?>
								<a href="<?php echo $escUrl((string) $gallery); ?>" data-fancybox="gallery-<?php echo (int) $i; ?>">
									<img src="<?php echo $escUrl((string) $gallery); ?>" alt="">
								</a>
							<?php } ?>
							</div>
						<?php } ?>
					</div> -->
        <div class="content text-center flex align-center">
            <h3 class="title">
                <?php $tip_link = !empty($val['link']) ? $escUrl((string) $val['link']) : ''; ?>
                <?php if($tip_link !== ''){ echo '<a href="'. $tip_link .'">'; } ?>
                <?php echo $escHtml((string) ($val['title'] ?? '')); ?>
                <?php if($tip_link !== ''){ echo '</a>'; } ?>
            </h3>
        </div>
    </li>
    <?php }
			echo '</ul>';
			echo '</div>';
			echo '</div>';
		}
	?>
    <?php echo do_shortcode('[section_partner]'); ?>
    <?php get_template_part('template-blocks/section-newspapers'); ?>
    <?php //get_template_part('template-blocks/section-posts'); ?>

    <?php $title_posts = get_field('title_posts');
	$sl_posts = get_field('sl_posts');
	if($sl_posts){ ?>
    <section class="section home-posts section-padding">
        <div class="container">
            <?php if($title_posts){
				echo '<h2 class="heading-title text-center">'. $escHtml((string) $title_posts) .'</h2>';
			} ?>
            <div class="home-posts__content">
                <?php if ( $sl_posts ) : ?>
                <div class="swiper-container">
                    <?php
						$autoplay = get_field('autoplay');
						$swiper_data = '';
						$_data = [
							'autoview'   => true,
							'loop' => true,
							'navigation' => true,
						];
						if ( $autoplay ) {
							$_data['autoplay'] = Helper::toBool( $autoplay );
						}
						try {
							$swiper_data = json_encode( $_data, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT | JSON_UNESCAPED_UNICODE );
						} catch ( \JsonException $e ) {}
						if ( $swiper_data ) : ?>
                    <div class="w-swiper swiper" data-options='<?= $escAttr($swiper_data) ?>'>
                        <div class="swiper-wrapper">
                            <?php foreach ( $sl_posts as $post ) :
										setup_postdata( $post );
										$post_title     = get_the_title( $post->ID );
										$post_title     = ! empty( $post_title ) ? $post_title : __( '(no title)', TEXT_DOMAIN );
										$post_permalink = $escUrl( (string) get_permalink( $post->ID ) );
										$post_thumbnail = get_the_post_thumbnail(
											$post->ID,
											'large',
											['alt' => Helper::escAttr( $post_title )]
										); ?>
                            <div class="swiper-slide">
                                <div class="item">
                                    <div class="cover">
                                        <span class="scale res ar-4-3">
                                            <?= $post_thumbnail ?>
                                            <a class="link-cover" href="<?= $post_permalink ?>"
                                                aria-label="<?= Helper::escAttr( $post_title ) ?>"></a>
                                        </span>
                                    </div>
                                    <div class="content">
                                        <h3 class="title">
                                            <a href="<?= $post_permalink ?>"
                                                aria-label="<?= Helper::escAttr( $post_title ) ?>"><?= $escHtml((string) $post_title) ?></a>
                                        </h3>
                                        <?= Helper::loopExcerpt( $post ) ?>
                                        <a href="<?= $post_permalink ?>" class="btn-see-more">Đọc tiếp <i
                                                class="fa-regular fa-arrow-right-long"></i></a>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif;
					wp_reset_postdata(); ?>
                    <?php echo '</div>';
			endif; ?>
                </div>
        </div>
    </section>
    <?php } ?>

</div>
<?php

// footer
get_footer( );
