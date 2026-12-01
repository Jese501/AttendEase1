  </div>
  <footer class="page-footer"><span>© <?= date('Y') ?> AttendEase</span><span>Attendance made simple and reliable.</span><?php $supportEmail = trim((string)(getenv('ATTENDEASE_SUPPORT_EMAIL') ?: '')); ?><?php if (filter_var($supportEmail, FILTER_VALIDATE_EMAIL)): ?><a href="mailto:<?= e($supportEmail) ?>">Help & support</a><?php else: ?><span>Contact your campus administrator for support.</span><?php endif; ?></footer>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.addEventListener('keydown', function (event) {
  if (event.key === '/' && !['INPUT', 'TEXTAREA'].includes(document.activeElement.tagName)) {
    event.preventDefault();
    document.querySelector('.top-search input')?.focus();
  }
});
</script>
</body>
</html>
