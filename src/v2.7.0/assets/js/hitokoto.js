/**
 * 一言组件
 */
(function() {
    var hitokotoText = document.getElementById('hitokoto-text');
    var hitokotoFrom = document.getElementById('hitokoto-from');
    if (!hitokotoText) return;

    var inFlight = false;
    function fetchHitokoto() {
        if (inFlight || document.hidden) return;
        inFlight = true;
        fetch('/api/hitokoto.php')
            .then(function(r) {
                if (!r.ok) throw new Error('一言暂不可用');
                return r.json();
            })
            .then(function(data) {
                hitokotoText.style.opacity = '0';
                setTimeout(function() {
                    hitokotoText.textContent = data.hitokoto || '';
                    hitokotoFrom.textContent = data.from ? '—— ' + data.from : '';
                    hitokotoText.style.opacity = '1';
                }, 300);
            })
            .catch(function() {
                hitokotoText.textContent = '生活不止眼前的代码，还有远方的Bug。';
                hitokotoFrom.textContent = '—— 博客';
            })
            .finally(function () { inFlight = false; });
    }

    hitokotoText.style.transition = 'opacity 0.3s ease';
    // 由组件加载器在接近视口时初始化；只在组件可见时刷新。
    var visible = true;
    if ('IntersectionObserver' in window) {
        var observer = new IntersectionObserver(function (entries) {
            visible = entries[0].isIntersecting;
            if (visible) fetchHitokoto();
        });
        observer.observe(hitokotoText);
    } else { fetchHitokoto(); }
    setInterval(function () { if (visible) fetchHitokoto(); }, 60000);
})();
