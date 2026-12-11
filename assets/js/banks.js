// Vietnamese Banks — logos from VietQR API (no CORS block)
// Format: https://img.vietqr.io/image/{BIN}-compact2.png
const VIETNAM_BANKS = [
    { code: 'VCB',   name: 'Vietcombank',       fullname: 'Vietnam Joint Stock Commercial Bank for Foreign Trade', color: '#006438', bin: '970436' },
    { code: 'VTB',   name: 'VietinBank',         fullname: 'Vietnam Joint Stock Commercial Bank for Industry and Trade', color: '#c8000a', bin: '970415' },
    { code: 'BIDV',  name: 'BIDV',               fullname: 'Bank for Investment and Development of Vietnam', color: '#1a56a0', bin: '970418' },
    { code: 'ACB',   name: 'ACB',                fullname: 'Asia Commercial Joint Stock Bank', color: '#004a8e', bin: '970416' },
    { code: 'TCB',   name: 'Techcombank',         fullname: 'Vietnam Technological and Commercial Joint Stock Bank', color: '#e31f26', bin: '970407' },
    { code: 'MB',    name: 'MBBank',              fullname: 'Military Commercial Joint Stock Bank', color: '#9b0000', bin: '970422' },
    { code: 'VPB',   name: 'VPBank',              fullname: 'Vietnam Prosperity Joint Stock Commercial Bank', color: '#007b40', bin: '970432' },
    { code: 'STB',   name: 'Sacombank',           fullname: 'Saigon Thuong Tin Commercial Joint Stock Bank', color: '#005bac', bin: '970403' },
    { code: 'TPB',   name: 'TPBank',              fullname: 'Tien Phong Commercial Joint Stock Bank', color: '#8b1a1a', bin: '970423' },
    { code: 'HDB',   name: 'HDBank',              fullname: 'Ho Chi Minh City Development Joint Stock Commercial Bank', color: '#1a3e6c', bin: '970437' },
    { code: 'SCB',   name: 'SCB',                 fullname: 'Saigon Commercial Joint Stock Bank', color: '#b22222', bin: '970429' },
    { code: 'SHB',   name: 'SHB',                 fullname: 'Saigon-Hanoi Commercial Joint Stock Bank', color: '#c8000a', bin: '970443' },
    { code: 'EIB',   name: 'Eximbank',            fullname: 'Vietnam Export Import Commercial Joint Stock Bank', color: '#004a8e', bin: '970431' },
    { code: 'MSB',   name: 'MSB',                 fullname: 'Vietnam Maritime Commercial Joint Stock Bank', color: '#e31f26', bin: '970426' },
    { code: 'OCB',   name: 'OCB',                 fullname: 'Orient Commercial Joint Stock Bank', color: '#005bac', bin: '970448' },
    { code: 'LPB',   name: 'LienVietPostBank',    fullname: 'Lien Viet Post Joint Stock Commercial Bank', color: '#0073be', bin: '970449' },
    { code: 'NAB',   name: 'Nam A Bank',          fullname: 'Nam A Commercial Joint Stock Bank', color: '#c00000', bin: '970428' },
    { code: 'SEAB',  name: 'SeABank',             fullname: 'Southeast Asia Commercial Joint Stock Bank', color: '#d4000d', bin: '970440' },
    { code: 'VIB',   name: 'VIB',                 fullname: 'Vietnam International Commercial Joint Stock Bank', color: '#005ca9', bin: '970441' },
    { code: 'ABB',   name: 'ABBank',              fullname: 'An Binh Commercial Joint Stock Bank', color: '#e60026', bin: '970425' },
    { code: 'MOMO',  name: 'MoMo',                fullname: 'MoMo Digital Wallet', color: '#ae2070', bin: null },
    { code: 'ZALO',  name: 'ZaloPay',             fullname: 'ZaloPay Digital Wallet', color: '#0068ff', bin: null },
    { code: 'VNPAY', name: 'VNPAY',               fullname: 'VNPAY Payment Gateway', color: '#005bac', bin: null },
    { code: 'VISA',  name: 'Visa',                fullname: 'Visa International',                  color: '#1a1f71', bin: null },
    { code: 'MC',    name: 'Mastercard',          fullname: 'Mastercard International',            color: '#eb001b', bin: null },
    { code: 'OTHER', name: 'Other',               fullname: 'Other Bank or Organization', color: '#475569', bin: null },
];

// Generate logo URL from VietQR
VIETNAM_BANKS.forEach(b => {
    if (b.bin) {
        b.logo = `https://img.vietqr.io/image/${b.bin}-compact2.png`;
    } else if (b.code === 'MOMO') {
        b.logo = 'https://upload.wikimedia.org/wikipedia/commons/thumb/7/7a/MoMo-Logo.svg/80px-MoMo-Logo.svg.png';
    } else if (b.code === 'ZALO') {
        b.logo = 'https://stc-oa.zdn.vn/uploads/2022/04/29/image_1651207801_zalopay.png';
    } else if (b.code === 'VISA') {
        b.logo = 'https://upload.wikimedia.org/wikipedia/commons/thumb/5/5e/Visa_Inc._logo.svg/100px-Visa_Inc._logo.svg.png';
    } else if (b.code === 'MC') {
        b.logo = 'https://upload.wikimedia.org/wikipedia/commons/thumb/2/2a/Mastercard-logo.svg/80px-Mastercard-logo.svg.png';
    } else {
        b.logo = null;
    }
});
