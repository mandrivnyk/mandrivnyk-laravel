/*
 * P-343: the delivery step of the checkout - the city and the branch of Nova Poshta can be picked from a list.
 *
 * The page puts the two addresses on the form (data-np-cities, data-np-branches) only when OUR copy of the carrier's
 * directory is fresh; without them this file is not even loaded. The lists come from our own server, never from the
 * carrier's. The fields stay plain text: whatever fails here (no list, a slow answer, an old browser) leaves the
 * visitor typing, and the request goes through. A pick is remembered in two hidden keys the server checks again.
 */
(function () {
    'use strict';

    var form = document.querySelector('[data-np-cities]');
    if (!form || !window.fetch) {
        return;
    }

    var citiesUrl = form.getAttribute('data-np-cities');
    var branchesUrl = form.getAttribute('data-np-branches');
    var city = form.elements.city;
    var cityRef = form.elements.city_ref;
    var branch = form.elements.branch_name;
    var branchRef = form.elements.branch_ref;
    var address = form.elements.branch_address;
    var cityList = document.getElementById('np-cities');
    var branchList = document.getElementById('np-branches');
    var cities = {};
    var branches = {};
    var timer = null;

    function get(url) {
        return fetch(url, {headers: {Accept: 'application/json'}}).then(function (response) {
            if (!response.ok) {
                throw new Error('list');
            }
            return response.json();
        });
    }

    function fill(list, items, valueOf, labelOf) {
        var map = {};
        list.innerHTML = '';
        items.forEach(function (item) {
            var option = document.createElement('option');
            option.value = valueOf(item);
            option.label = labelOf(item);
            list.appendChild(option);
            map[option.value] = item;
        });
        return map;
    }

    function loadBranches(ref) {
        get(branchesUrl + '?city=' + encodeURIComponent(ref)).then(function (body) {
            if (cityRef.value === ref) {
                branches = fill(branchList, body.data, function (b) { return b.name; }, function (b) { return b.address; });
            }
        }).catch(function () {});
    }

    function forgetBranch() {
        branchRef.value = '';
        branches = {};
        branchList.innerHTML = '';
    }

    function sync() {
        var on = form.elements.method.value === 'nova_poshta';
        if (on) {
            city.setAttribute('list', 'np-cities');
            branch.setAttribute('list', 'np-branches');
        } else {
            city.removeAttribute('list');
            branch.removeAttribute('list');
        }
        city.setAttribute('autocomplete', on ? 'off' : 'on');
        branch.setAttribute('autocomplete', on ? 'off' : 'on');
    }

    city.addEventListener('input', function () {
        var picked = cities[city.value];
        if (picked) {
            city.value = picked.name;
            if (cityRef.value !== picked.ref) {
                cityRef.value = picked.ref;
                forgetBranch();
                loadBranches(picked.ref);
            }
            return;
        }
        cityRef.value = '';
        forgetBranch();
        window.clearTimeout(timer);
        var typed = city.value.trim();
        if (typed.length < 2 || form.elements.method.value !== 'nova_poshta') {
            return;
        }
        timer = window.setTimeout(function () {
            get(citiesUrl + '?q=' + encodeURIComponent(typed)).then(function (body) {
                cities = fill(cityList, body.data, function (c) { return c.label; }, function (c) { return c.label; });
            }).catch(function () {});
        }, 200);
    });

    branch.addEventListener('input', function () {
        var picked = branches[branch.value];
        if (picked) {
            branchRef.value = picked.ref;
            address.value = picked.address;
        } else {
            branchRef.value = '';
        }
    });

    form.addEventListener('change', function (event) {
        if (event.target.name === 'method') {
            sync();
        }
    });

    sync();
}());
