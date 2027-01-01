// The address part after # says which colour theme and which version to show, for example #dark-new.
{
const root = document.documentElement;
const show = () => {
    const [theme, version] = (location.hash.slice(1) || 'default-new').split('-');
    if (theme === 'default') root.removeAttribute('data-ospos-theme'); else root.setAttribute('data-ospos-theme', theme);
    document.querySelector('.ospos-theme-switch select')?.querySelectorAll('option').forEach(o => { o.selected = o.value === (theme === 'default' ? '' : theme); });
    if (!document.querySelector('.sample')) document.body.classList.toggle('new', version === 'new');
};
show(); addEventListener('hashchange', show);
document.addEventListener('click', e => { if (e.target.closest('a, button, [type=submit]')) e.preventDefault(); });
document.addEventListener('submit', e => e.preventDefault());
}
