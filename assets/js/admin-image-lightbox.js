(function($){
  var returnFocus = null;
  function t(key, fallback){
    var i18n = window.tcarmImageLightboxI18n || window.tcarmAdminI18n || {};
    return typeof i18n[key] === 'string' && i18n[key] !== '' ? i18n[key] : fallback;
  }
  function escHtml(value){
    return $('<div>').text(value || '').html();
  }
  function escAttr(value){
    return escHtml(value).replace(/"/g, '&quot;');
  }
  function ensureLightbox(){
    var $box = $('#tcarm-image-lightbox');
    if ($box.length) return $box;
    $box = $('<div class="tcarm-image-lightbox" id="tcarm-image-lightbox" aria-hidden="true" hidden><div class="tcarm-image-lightbox__dialog" role="dialog" aria-modal="true" aria-label="'+escAttr(t('imagePreview', 'Image preview'))+'" tabindex="-1"><button type="button" class="tcarm-image-lightbox__close" aria-label="'+escAttr(t('close', 'Close'))+'"><span aria-hidden="true">&times;</span></button><img class="tcarm-image-lightbox__image" alt="" hidden><p class="tcarm-image-lightbox__message" role="status" aria-live="polite"></p><div class="tcarm-image-lightbox__caption"></div></div></div>');
    $('body').append($box);
    return $box;
  }
  function isOpen(){
    return $('#tcarm-image-lightbox').attr('aria-hidden') === 'false';
  }
  function openLightbox(url, caption, trigger){
    var $box = ensureLightbox();
    var $image = $('<img class="tcarm-image-lightbox__image" hidden>').attr('alt', caption || '');
    var $message = $box.find('.tcarm-image-lightbox__message');
    returnFocus = trigger;
    $box.find('.tcarm-image-lightbox__image').off('.tcarmImageLightbox').removeAttr('src').replaceWith($image);
    $message.text(t('loadingImage', 'Loading image...')).prop('hidden', false);
    $box.find('.tcarm-image-lightbox__caption').text(caption || '');
    $image.on('load.tcarmImageLightbox', function(){
      if (!isOpen() || $box.find('.tcarm-image-lightbox__image')[0] !== this) return;
      $message.prop('hidden', true).text('');
      $image.prop('hidden', false);
    }).on('error.tcarmImageLightbox', function(){
      if (!isOpen() || $box.find('.tcarm-image-lightbox__image')[0] !== this) return;
      $image.prop('hidden', true);
      $message.text(t('imageLoadFailed', 'The image could not be loaded. Please refresh the page and try again.')).prop('hidden', false);
    });
    $box.attr('aria-hidden', 'false').prop('hidden', false);
    $('body').addClass('tcarm-image-lightbox-open');
    $box.find('.tcarm-image-lightbox__close')[0].focus();
    $image.attr('src', url);
  }
  function closeLightbox(){
    var $box = $('#tcarm-image-lightbox');
    if (!isOpen()) return;
    $box.attr('aria-hidden', 'true').prop('hidden', true);
    $box.find('.tcarm-image-lightbox__image').off('.tcarmImageLightbox').removeAttr('src');
    $('body').removeClass('tcarm-image-lightbox-open');
    var trigger = returnFocus;
    returnFocus = null;
    if (trigger && document.documentElement.contains(trigger)) trigger.focus();
  }
  $(document).on('click.tcarmImageLightbox', 'a[data-tcarm-image-lightbox="1"]', function(e){
    var href = $(this).attr('href');
    if (!href) return;
    e.preventDefault();
    openLightbox(href, $(this).attr('data-tcarm-lightbox-caption') || $(this).text().trim(), this);
  });
  $(document).on('click.tcarmImageLightbox', '#tcarm-image-lightbox', function(e){
    if (e.target === this || $(e.target).closest('.tcarm-image-lightbox__close', this).length) {
      e.preventDefault();
      closeLightbox();
    }
  });
  $(document).on('keydown.tcarmImageLightbox', function(e){
    if (!isOpen()) return;
    if (e.key === 'Escape') {
      e.preventDefault();
      closeLightbox();
    } else if (e.key === 'Tab') {
      // The close button is the dialog's only interactive control.
      e.preventDefault();
      $('#tcarm-image-lightbox .tcarm-image-lightbox__close')[0].focus();
    }
  });
  $(document).on('focusin.tcarmImageLightbox', function(e){
    var box = document.getElementById('tcarm-image-lightbox');
    if (isOpen() && box && !box.contains(e.target)) {
      $(box).find('.tcarm-image-lightbox__close')[0].focus();
    }
  });
})(jQuery);
