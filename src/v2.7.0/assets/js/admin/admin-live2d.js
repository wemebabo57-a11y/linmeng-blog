// 看板娘模型表单：预设一键填入 + 编辑回填 + 重置
(function () {
  function onReady(fn) {
    if (document.readyState !== 'loading') fn();
    else document.addEventListener('DOMContentLoaded', fn);
  }
  onReady(function () {
    document.querySelectorAll('[data-preset-url]').forEach(function (a) {
      a.addEventListener('click', function (ev) {
        ev.preventDefault();
        var input = document.getElementById('live2d_json_url');
        if (input) {
          input.value = a.getAttribute('data-preset-url') || '';
          input.focus();
        }
        var nameInput = document.getElementById('live2d_name');
        if (nameInput && !nameInput.value) {
          nameInput.value = (a.textContent || '').trim();
        }
      });
    });
    document.querySelectorAll('[data-edit-live2d-id]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        document.getElementById('live2d_model_id').value = btn.getAttribute('data-edit-live2d-id') || '0';
        document.getElementById('live2d_name').value = btn.getAttribute('data-edit-live2d-name') || '';
        document.getElementById('live2d_json_url').value = btn.getAttribute('data-edit-live2d-url') || '';
        document.getElementById('live2d_preview_url').value = btn.getAttribute('data-edit-live2d-preview') || '';
        document.getElementById('live2d_sort').value = btn.getAttribute('data-edit-live2d-sort') || '0';
        document.getElementById('live2d_model_enabled').checked = (btn.getAttribute('data-edit-live2d-enabled') || '1') === '1';
        var submit = document.getElementById('live2d_submit_btn');
        if (submit) submit.textContent = '保存修改';
        window.scrollTo({ top: 0, behavior: 'smooth' });
      });
    });
    var reset = document.getElementById('reset-live2d-form');
    if (reset) {
      reset.addEventListener('click', function () {
        document.getElementById('live2d_model_id').value = '0';
        document.getElementById('live2d_name').value = '';
        document.getElementById('live2d_json_url').value = '';
        document.getElementById('live2d_preview_url').value = '';
        document.getElementById('live2d_sort').value = '0';
        document.getElementById('live2d_model_enabled').checked = true;
        var submit = document.getElementById('live2d_submit_btn');
        if (submit) submit.textContent = '添加模型';
      });
    }
  });
})();
