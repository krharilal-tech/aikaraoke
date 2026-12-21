(function ($) {
  'use strict';

  const YOUTUBE_URL_PATTERN = /^https?:\/\/(www\.|m\.|music\.)?(youtube\.com\/(watch\?v=|shorts\/)|youtu\.be\/)[\w-]{6,}/i;

  const $form = $('#generateForm');
  const $url = $('#youtubeUrl');
  const $error = $('#urlError');
  const $btn = $('#generateBtn');

  function isValidYoutubeUrl(value) {
    return YOUTUBE_URL_PATTERN.test(value.trim());
  }

  // Kept in sync with JobController::MAX_UPLOAD_BYTES / UPLOAD_EXTENSIONS.
  const MAX_UPLOAD_BYTES = 200 * 1024 * 1024;
  const UPLOAD_EXTENSION_PATTERN = /\.(mp3|wav|flac|m4a|aac|ogg|oga|opus|wma|aif|aiff|amr|mp4|m4v|mov|mkv|webm|avi|wmv|flv|3gp|mpeg|mpg)$/i;
  const PENDING_SOURCE_KEY = 'aikaraoke_pending_source';

  const $dropZone = $('#dropZone');
  const $songFile = $('#songFile');
  // Matches the tab the page opens on (Views/home/index.php).
  let source = 'upload';
  let songFile = null;

  function showError(message) {
    $error.text(message).css('display', 'block');

    if (source === 'upload') {
      $dropZone.addClass('is-invalid');
    } else {
      $url.addClass('is-invalid');
    }
  }

  function clearError() {
    $error.css('display', 'none');
    $url.removeClass('is-invalid');
    $dropZone.removeClass('is-invalid');
  }

  function setSource(next) {
    source = next;
    clearError();

    $('.source-switch-btn').each(function () {
      const active = $(this).data('source') === next;
      $(this).toggleClass('active', active).attr('aria-selected', active ? 'true' : 'false');
    });

    $('#youtubePanel').toggleClass('d-none', next !== 'youtube');
    $('#uploadPanel').toggleClass('d-none', next !== 'upload');
  }

  function formatSize(bytes) {
    return bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(bytes / 1024)) + ' KB';
  }

  function setSongFile(file) {
    clearError();

    if (file && !UPLOAD_EXTENSION_PATTERN.test(file.name)) {
      showError("That doesn't look like an audio or video file. Try MP3, WAV, FLAC, M4A or MP4.");
      file = null;
    } else if (file && file.size > MAX_UPLOAD_BYTES) {
      showError('That file is ' + formatSize(file.size) + '. Files can be at most 200 MB.');
      file = null;
    }

    songFile = file || null;
    $('#dropZoneEmpty').toggleClass('d-none', songFile !== null);
    $('#dropZoneFile').toggleClass('d-none', songFile === null);

    if (songFile) {
      $('#songFileName').text(songFile.name);
      $('#songFileSize').text(formatSize(songFile.size));
    }
  }

  $('.source-switch-btn').on('click', function () {
    setSource($(this).data('source'));
  });

  $songFile.on('change', function () {
    setSongFile(this.files && this.files[0]);
    this.value = '';
  });

  $('#songFileRemove').on('click', function (event) {
    // Inside the drop zone's <label>: don't also open the file picker.
    event.preventDefault();
    event.stopPropagation();
    setSongFile(null);
  });

  $dropZone
    .on('dragenter dragover', function (event) {
      event.preventDefault();
      $dropZone.addClass('is-dragging');
    })
    .on('dragleave dragend', function () {
      $dropZone.removeClass('is-dragging');
    })
    .on('drop', function (event) {
      event.preventDefault();
      $dropZone.removeClass('is-dragging');

      const files = event.originalEvent.dataTransfer && event.originalEvent.dataTransfer.files;
      setSongFile(files && files[0]);
    });

  const PENDING_URL_KEY = 'aikaraoke_pending_url';
  const PENDING_KEEP_VOCALS_KEY = 'aikaraoke_pending_keep_vocals';
  const PENDING_LANGUAGE_KEY = 'aikaraoke_pending_language';
  const PENDING_LYRICS_KEY = 'aikaraoke_pending_lyrics';
  // Set when the song is waiting for credits rather than for signing in.
  const PENDING_CREDITS_KEY = 'aikaraoke_pending_credits';

  // Kept in sync with JobController::MAX_LYRICS_LENGTH.
  const MAX_LYRICS_LENGTH = 10000;
  const MAX_LYRICS_FILE_BYTES = 200 * 1024;

  const $useLyrics = $('#useLyrics');
  const $lyricsPanel = $('#lyricsPanel');
  const $lyrics = $('#lyrics');
  const $lyricsError = $('#lyricsError');

  function showLyricsError(message) {
    $lyricsError.text(message).css('display', 'block');
    $lyrics.addClass('is-invalid');
  }

  function clearLyricsError() {
    $lyricsError.css('display', 'none');
    $lyrics.removeClass('is-invalid');
  }

  function updateLyricsCount() {
    $('#lyricsCount').text($lyrics.val().length.toLocaleString('en-IN') + ' / 10,000');
  }

  function setLyricsOpen(open) {
    $useLyrics.prop('checked', open).attr('aria-expanded', open ? 'true' : 'false');
    $lyricsPanel.toggleClass('d-none', !open);
  }

  // Empty when the option is off, so the job finds lyrics as before.
  // Kept in sync with JobController::lyricsLookTooShort(): a pasted title
  // instead of the lyrics made a video with four words in it (job 498).
  function lyricsLookTooShort(text) {
    const lines = text.split('\n')
      .map(function (line) { return line.replace(/\[[^\]]*\]/g, '').trim(); })
      .filter(function (line) { return line !== ''; });
    const joined = lines.join(' ');
    const words = joined.split(/\s+/).filter(Boolean).length;

    return lines.length < 3 || (words < 15 && joined.length < 40);
  }

  function pastedLyrics() {
    return $useLyrics.is(':checked') ? $lyrics.val().trim() : '';
  }

  $useLyrics.on('change', function () {
    setLyricsOpen(this.checked);
    clearLyricsError();

    if (this.checked) {
      $lyrics.trigger('focus');
    }
  });

  $lyrics.on('input', function () {
    clearLyricsError();
    updateLyricsCount();
  });

  // Read in the browser, so the user can check and fix the text before
  // submitting. Nothing is uploaded until the form is sent.
  $('#lyricsFile').on('change', function () {
    const file = this.files && this.files[0];
    this.value = '';

    if (!file) {
      return;
    }

    if (!/\.(txt|lrc)$/i.test(file.name)) {
      showLyricsError('Please choose a .txt or .lrc file.');
      return;
    }

    if (file.size > MAX_LYRICS_FILE_BYTES) {
      showLyricsError('That file is too large for a lyrics file.');
      return;
    }

    const reader = new FileReader();

    reader.onload = function () {
      const text = String(reader.result || '').replace(/^﻿/, '').replace(/\r\n?/g, '\n');

      if (text.length > MAX_LYRICS_LENGTH) {
        showLyricsError('Those lyrics are longer than 10,000 characters.');
        return;
      }

      clearLyricsError();
      $lyrics.val(text);
      updateLyricsCount();
    };

    reader.onerror = function () {
      showLyricsError('Could not read that file. Please paste the lyrics instead.');
    };

    reader.readAsText(file, 'UTF-8');
  });

  $url.on('input', clearError);

  // A user who wasn't signed in gets bounced to /login (see the submit
  // handler's 401 branch below), which throws away whatever they'd typed —
  // stashing it client-side and restoring it here means they don't have to
  // re-paste the URL after signing in.
  (function restorePendingUrl() {
    const waitedForCredits = sessionStorage.getItem(PENDING_CREDITS_KEY) === '1';
    sessionStorage.removeItem(PENDING_CREDITS_KEY);

    // A browser can't keep a chosen file across the sign-in page, so an
    // upload comes back to the upload tab with the other choices restored.
    if (sessionStorage.getItem(PENDING_SOURCE_KEY) === 'upload') {
      sessionStorage.removeItem(PENDING_SOURCE_KEY);
      setSource('upload');
      restoreOptions();
      showError((waitedForCredits ? '' : "You're signed in. ") + 'Please choose your song file again.');
      return;
    }

    const pendingUrl = sessionStorage.getItem(PENDING_URL_KEY);

    if (!pendingUrl) {
      return;
    }

    sessionStorage.removeItem(PENDING_URL_KEY);

    setSource('youtube');
    $url.val(pendingUrl);
    restoreOptions();

    // Not after running out of credits: they may not have bought any, and
    // would be sent straight back to the pricing page.
    if (window.AK.isAuthenticated && !waitedForCredits) {
      $form.trigger('submit');
    }
  })();

  // The language, keep-vocals and lyrics choices saved before sign-in.
  function restoreOptions() {
    if (sessionStorage.getItem(PENDING_KEEP_VOCALS_KEY) === '1') {
      $('#keepVocals').prop('checked', true);
    }
    sessionStorage.removeItem(PENDING_KEEP_VOCALS_KEY);

    const pendingLanguage = sessionStorage.getItem(PENDING_LANGUAGE_KEY);

    if (pendingLanguage) {
      $('#language').val(pendingLanguage);
    }
    sessionStorage.removeItem(PENDING_LANGUAGE_KEY);

    const pendingLyrics = sessionStorage.getItem(PENDING_LYRICS_KEY);

    if (pendingLyrics) {
      setLyricsOpen(true);
      $lyrics.val(pendingLyrics);
      updateLyricsCount();
    }
    sessionStorage.removeItem(PENDING_LYRICS_KEY);
  }

  function saveOptions(lyrics) {
    sessionStorage.setItem(PENDING_KEEP_VOCALS_KEY, $('#keepVocals').is(':checked') ? '1' : '0');
    sessionStorage.setItem(PENDING_LANGUAGE_KEY, $('#language').val());

    if (lyrics) {
      sessionStorage.setItem(PENDING_LYRICS_KEY, lyrics);
    }
  }

  function resetButton() {
    $btn.prop('disabled', false).html('<i class="bi bi-magic me-2"></i>Generate Karaoke');
  }

  $form.on('submit', function (event) {
    event.preventDefault();

    const url = $url.val() || '';

    if (source === 'youtube' && !isValidYoutubeUrl(url)) {
      showError('Please enter a valid YouTube video URL (youtube.com or youtu.be).');
      return;
    }

    if (source === 'upload' && !songFile) {
      showError('Please choose a song file to upload.');
      return;
    }

    clearError();

    const lyrics = pastedLyrics();

    if ($useLyrics.is(':checked') && !lyrics) {
      showLyricsError('Paste the lyrics or upload a file, or turn this option off.');
      return;
    }

    if (lyrics && lyricsLookTooShort(lyrics)) {
      showLyricsError('That looks like a title, not the full lyrics. Paste all the lyrics (one line per sung line), or turn this option off and we\'ll find them for you.');
      return;
    }

    if (lyrics.length > MAX_LYRICS_LENGTH) {
      showLyricsError('Lyrics can be at most 10,000 characters.');
      return;
    }

    // Sign in before sending a file of up to 200 MB, not after.
    if (source === 'upload' && !window.AK.isAuthenticated) {
      sessionStorage.setItem(PENDING_SOURCE_KEY, 'upload');
      saveOptions(lyrics);
      window.location.href = window.AK.baseUrl + '/login?next=%2F';
      return;
    }

    $btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-2"></span>Starting...');

    const data = new FormData();
    data.append('source', source);
    data.append('keep_vocals', $('#keepVocals').is(':checked') ? '1' : '0');
    data.append('language', $('#language').val());
    data.append('lyrics', lyrics);
    data.append('_csrf', window.AK.csrfToken);

    if (source === 'upload') {
      data.append('song_file', songFile, songFile.name);
    } else {
      data.append('youtube_url', url);
    }

    $.ajax({
      url: window.AK.baseUrl + '/jobs',
      method: 'POST',
      data: data,
      processData: false,
      contentType: false,
      dataType: 'json',
      xhr: function () {
        const xhr = $.ajaxSettings.xhr();

        if (source === 'upload' && xhr.upload) {
          xhr.upload.addEventListener('progress', function (progress) {
            if (!progress.lengthComputable) {
              return;
            }

            const percent = Math.floor((progress.loaded / progress.total) * 100);
            const label = percent < 100 ? 'Uploading ' + percent + '%…' : 'Starting...';
            $btn.html('<span class="spinner-border spinner-border-sm me-2"></span>' + label);
          });
        }

        return xhr;
      },
    })
      .done(function (response) {
        if (response && response.success && response.job_id) {
          window.location.href = window.AK.baseUrl + '/jobs/' + response.job_id;
          return;
        }

        showError((response && response.message) || 'Something went wrong. Please try again.');
        resetButton();
      })
      .fail(function (xhr) {
        if (xhr.status === 401 || xhr.status === 402) {
          if (source === 'upload') {
            sessionStorage.setItem(PENDING_SOURCE_KEY, 'upload');
          } else {
            sessionStorage.setItem(PENDING_URL_KEY, url);
          }

          saveOptions(lyrics);

          if (xhr.status === 402) {
            sessionStorage.setItem(PENDING_CREDITS_KEY, '1');
            window.location.href = window.AK.baseUrl + '/pricing?from=limit';
            return;
          }

          window.location.href = window.AK.baseUrl + '/login?next=%2F';
          return;
        }

        if (xhr.status === 413 && !(xhr.responseJSON && xhr.responseJSON.message)) {
          showError('That file is too big for the server. Please try a smaller file.');
          resetButton();
          return;
        }

        const message = (xhr.responseJSON && xhr.responseJSON.message) || 'Could not start the job. Please try again.';
        showError(message);
        resetButton();
      });
  });
})(jQuery);
