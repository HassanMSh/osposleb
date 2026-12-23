var assert = require('assert');
var ospos = require('./ospos');

describe("test receiving quantity", function () {

    var def_timeout = 10000;

    var item = {
        name: "recvQty",
        category: "aCategory",
        cost_price: 10,
        unit_price: 20,
        receiving_quantity: 2
    };

    it("should be able to create item with receiving quantity", function (done) {
        return ospos.create_item(this.browser, item).then(done, done);
    });

    it("should receive item quantities as pieces", function (done) {
        this.browser.get(ospos.url('/index.php/receivings')).elementById("item").clear().type(item.name)
            .elementByCssSelector(".ui-autocomplete .ui-menu-item", def_timeout).click()
            .elementByCssSelector("#cart_contents tr.receiving-line input[name='receiving_quantity']").getValue().then(function (value) {
                assert.strictEqual(value, "1", "new receiving lines should always count one piece per entered quantity");
            }).elementByCssSelector("#cart_contents tr.receiving-line .receiving-qty-cell").text().then(function (value) {
                assert.strictEqual(value.indexOf("×"), -1, "new receiving lines should not show an old pack multiplier");
            }).elementById("finish_receiving_button", def_timeout).click()
            .elementByCssSelector("#receipt_items tr:nth-child(2) td:nth-last-child(2)", def_timeout).text().then(function (value) {
                assert(/1\s+x\s+1/.test(value), "new receiving receipt should show a one-piece multiplier");
            }).then(done, done);
    });

});
