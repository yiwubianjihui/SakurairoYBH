<?php
//Sakura样式导航栏
if (!defined('ABSPATH')) {
  exit;
}
?>
<?php 
$nav_style = iro_opt('sakura_nav_style');
$nav_text_logo = $args['nav_text_logo'] ?? iro_opt('nav_text_logo');
$nav_text_logo = is_array($nav_text_logo) ? $nav_text_logo : array();
// Direct template previews can bypass header.php.
if (!isset($args['nav_text_logo'])) {
    $custom = iro_opt('text_logo');
    if (is_string($custom['text'] ?? null) && trim($custom['text']) !== '' &&
        (trim((string) ($nav_text_logo['text'] ?? '')) === '' || iro_opt('text_logo_options'))) {
        $nav_text_logo['text'] = trim($custom['text']);
        if (!empty($custom['font'])) $nav_text_logo['font_name'] = $custom['font'];
    }
}
$gap = $nav_style['option_spacing'] ?? 14;
$gap = is_scalar($gap) && preg_match('/^([0-9]+(?:\.[0-9]+)?)(?:px)?$/iD', trim((string) $gap), $match)
    ? (float) $match[1] : 14;
$show_search = (bool)iro_opt('nav_menu_search');
$distribution = $nav_style['distribution'] ?? 'right';
if (in_array($distribution, array('left', 'right', 'center', 'flex-start', 'flex-end'), true)) {
    // A long right-aligned flex row otherwise scrolls past its first item.
    $distribution = 'safe ' . $distribution;
} elseif (!in_array($distribution, array('space-between', 'space-around', 'space-evenly'), true)) {
    $distribution = 'flex-start';
}
?>
<style>
  <?php if (!empty($nav_text_logo['font_name'])){ ?>
  .site-branding a{
    font-family: <?php echo esc_html($nav_text_logo['font_name']); ?> !important;
  }
  <?php } ?>

  .menu-wrapper .sakura_nav .menu{
    justify-content: <?php echo esc_html($distribution); ?>;
  }

  .menu-wrapper .sakura_nav > .menu > li {
    margin: 0 <?php echo esc_attr((string) $gap); ?>px;
  }

  <?php //sakurairo classic 基于 sakura样式再层叠
  if(($nav_style['style'] ?? '') === 'sakurairo') { ?>
  @media (min-width: 861px) {
      .site-header{
      position: fixed;
      border-radius: <?php echo (iro_opt('nav_menu_cover_radius',14)??'14') ?>px;
      width: 95%;
      height: 60px;
      left: 2.5% ;
      top: 2.5% ;
      border: 1.5px solid transparent !important;
      border-bottom: 1.5px solid transparent !important;
    }

    .site-header.bg{
      top: 0!important;
      left: 0!important;
      width: 100% !important;
      border-radius: 0 !important;
      border-bottom: 1.5px solid #FFFFFF !important;
    }

    .site-header:hover{
      top: 2.5%;
    }

    body.dark .site-header:hover {
      border-bottom: solid transparent !important;
    }

    body.dark .site-header.bg{
      border-bottom: 1.5px solid #7d7d7d30 !important;
    }
  }
  <?php } ?>
</style>

<header class="site-header no-select" role="banner">
  <?php //移动端结构 ?>
  <button type="button" class="mo-nav-button" aria-controls="ybh-mobile-nav" aria-expanded="false" aria-label="<?php esc_attr_e('Menu', 'sakurairo'); ?>">
      <i class="fa-solid fa-bars" aria-hidden="true"></i>
  </button>
  <div class="sakura_nav mobile-nav" id="ybh-mobile-nav">
    <?php echo ybh_inbox_trigger(true); ?>

    <?php if($show_search): // 移动端搜索?>
    <div class="mo-menu-search">
      <form class="search-form" method="get" action="<?php echo esc_url(home_url()); ?>" role="search">
          <input class="search-input" type="search" name="s" placeholder="<?php esc_attr_e('Search...', 'sakurairo'); ?>" required>
      </form>
    </div>
    <?php endif; ?>

  <?php wp_nav_menu([
            'depth' => 2, 
            'theme_location' => 'primary', 
            'container' => 'div', 
            'container_class' => 'mo_nav_item',
            'walker' => new Iro_mo_nav(),
            ]); ?>
  </div>
  <?php //移动端结构结束 ?>

  <?php //logo开始
  if (iro_opt('iro_logo') || !empty($nav_text_logo['text'])): ?>
    <div class="site-branding">
      <a href="<?php echo esc_url(home_url('/')); ?>">
        <?php if (iro_opt('iro_logo')): ?>
          <div class="site-title-logo">
            <img alt="<?php echo esc_attr(get_bloginfo('name')); ?>"
              src="<?php echo esc_url(iro_opt('iro_logo')); ?>"
              width="auto" height="auto"
              loading="lazy"
              decoding="async"
              alt="<?= esc_attr(get_bloginfo('name')); ?>">
          </div>
        <?php endif; ?>
        <?php if (!empty($nav_text_logo['text'])): ?>
          <div class="site-title">
          <?php echo esc_html($nav_text_logo['text']); ?>
          </div>
        <?php endif; ?>
      </a>
    </div>
  <?php endif; //logo结束?>

  <div class="menu-wrapper">
    <?php wp_nav_menu(['depth' => 2, 'theme_location' => 'primary', 'container' => 'nav', 'container_class' => 'sakura_nav']); //菜单?>

    <?php get_template_part('layouts/ybh-nav-tools', null, array('search' => $show_search)); ?>
  </div>

  <?php get_template_part('layouts/ybh-account'); ?>
  <button type="button" class="mo-toc-button" aria-expanded="false" aria-label="<?php esc_attr_e('Contents', 'sakurairo'); ?>">
          <i class="fa-solid fa-bookmark" aria-hidden="true"></i>
      </button>

  <?php get_template_part('layouts/mo_toc_menu');?> 

  <script><?php //置顶时添加底色 ?>
    document.addEventListener('DOMContentLoaded', function(){
      let header = document.querySelector('.site-header');
      function sakuraScroll() {
        if (window.scrollY > 0) {
          header.classList.add('bg');
        } else {
          if (window.innerWidth <= 860) {
          //do nothing
          } else {
            header.classList.remove('bg');
          } 
        }
      }
      window.addEventListener('scroll', sakuraScroll);
      document.addEventListener('pjax:complete',function(){
        header = document.querySelector('.site-header');
      })
      if (window.innerWidth <= 860) {
        header.classList.add('bg');
      }
    })
  </script>

</header>
