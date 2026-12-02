var base64EncodeChars="ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";var base64DecodeChars=new Array(-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,-1,62,-1,-1,-1,63,52,53,54,55,56,57,58,59,60,61,-1,-1,-1,-1,-1,-1,-1,0,1,2,3,4,5,6,7,8,9,10,11,12,13,14,15,16,17,18,19,20,21,22,23,24,25,-1,-1,-1,-1,-1,-1,26,27,28,29,30,31,32,33,34,35,36,37,38,39,40,41,42,43,44,45,46,47,48,49,50,51,-1,-1,-1,-1,-1);function base64encode(str){var out,i,len;var c1,c2,c3;len=str.length;i=0;out="";while(i<len){c1=str.charCodeAt(i++)&0xff;if(i==len){out+=base64EncodeChars.charAt(c1>>2);out+=base64EncodeChars.charAt((c1&0x3)<<4);out+="==";break}c2=str.charCodeAt(i++);if(i==len){out+=base64EncodeChars.charAt(c1>>2);out+=base64EncodeChars.charAt(((c1&0x3)<<4)|((c2&0xF0)>>4));out+=base64EncodeChars.charAt((c2&0xF)<<2);out+="=";break}c3=str.charCodeAt(i++);out+=base64EncodeChars.charAt(c1>>2);out+=base64EncodeChars.charAt(((c1&0x3)<<4)|((c2&0xF0)>>4));out+=base64EncodeChars.charAt(((c2&0xF)<<2)|((c3&0xC0)>>6));out+=base64EncodeChars.charAt(c3&0x3F)}return out}function base64decode(str){var c1,c2,c3,c4;var i,len,out;len=str.length;i=0;out="";while(i<len){do{c1=base64DecodeChars[str.charCodeAt(i++)&0xff]}while(i<len&&c1==-1);if(c1==-1)break;do{c2=base64DecodeChars[str.charCodeAt(i++)&0xff]}while(i<len&&c2==-1);if(c2==-1)break;out+=String.fromCharCode((c1<<2)|((c2&0x30)>>4));do{c3=str.charCodeAt(i++)&0xff;if(c3==61)return out;c3=base64DecodeChars[c3]}while(i<len&&c3==-1);if(c3==-1)break;out+=String.fromCharCode(((c2&0XF)<<4)|((c3&0x3C)>>2));do{c4=str.charCodeAt(i++)&0xff;if(c4==61)return out;c4=base64DecodeChars[c4]}while(i<len&&c4==-1);if(c4==-1)break;out+=String.fromCharCode(((c3&0x03)<<6)|c4)}return out}function utf16to8(str){var out,i,len,c;out="";len=str.length;for(i=0;i<len;i++){c=str.charCodeAt(i);if((c>=0x0001)&&(c<=0x007F)){out+=str.charAt(i)}else if(c>0x07FF){out+=String.fromCharCode(0xE0|((c>>12)&0x0F));out+=String.fromCharCode(0x80|((c>>6)&0x3F));out+=String.fromCharCode(0x80|((c>>0)&0x3F))}else{out+=String.fromCharCode(0xC0|((c>>6)&0x1F));out+=String.fromCharCode(0x80|((c>>0)&0x3F))}}return out}function utf8to16(str){var out,i,len,c;var char2,char3;out="";len=str.length;i=0;while(i<len){c=str.charCodeAt(i++);switch(c>>4){case 0:case 1:case 2:case 3:case 4:case 5:case 6:case 7:out+=str.charAt(i-1);break;case 12:case 13:char2=str.charCodeAt(i++);out+=String.fromCharCode(((c&0x1F)<<6)|(char2&0x3F));break;case 14:char2=str.charCodeAt(i++);char3=str.charCodeAt(i++);out+=String.fromCharCode(((c&0x0F)<<12)|((char2&0x3F)<<6)|((char3&0x3F)<<0));break}}return out}

var MacPlayer = {
    GetDate: function (format, date) {
        date = date || new Date();
        var weekday = '日一二三四五六'.charAt(date.getDay());
        // Existing playback adapters use the original zero-based month tokens.
        var values = {
            y: date.getFullYear() % 100, M: date.getMonth(), w: weekday,
            d: date.getDate(), h: date.getHours(), m: date.getMinutes(), s: date.getSeconds()
        };
        return format.replace(/yyyy|YYYY|yy|YY|MM|M|w|W|dd|DD|d|D|hh|HH|h|H|mm|m|ss|SS|s|S/g, function (token) {
            if (token.length === 4) { return date.getFullYear(); }
            var key = token.charAt(0);
            var value = values[key === 'M' ? key : key.toLowerCase()];
            return token.length === 2 && value < 10 ? '0' + value : value;
        });
    },

    GetUrl: function (sid, nid) {
        return this.Link.replace(/\{sid\}/g, sid).replace(/\{nid\}/g, nid);
    },

    Go: function (sid, nid) {
        location.href = this.GetUrl(sid, nid);
    },

    Show: function () {
        var buffer = document.getElementById('buffer');
        if (this.Prestrain) {
            buffer.src = this.Prestrain;
            setTimeout(function () { MacPlayer.AdsEnd(); }, this.Second * 1000);
        } else {
            this.AdsEnd();
        }
        document.getElementById('playleft').innerHTML = this.Html || '';
    },

    AdsStart: function () {
        if (this.Buffer) {
            $('#buffer').attr('src', this.Buffer).show();
        }
    },

    AdsEnd: function () {
        $('#buffer').hide();
    },

    Install: function () {
        this.Status = false;
        $('#install').show();
    },

    ShowFrame: function (url, external) {
        var frame = document.createElement('iframe');
        var address = document.createElement('a');
        address.href = url;
        if (!url || !/^https?:$/.test(address.protocol)) {
            this.Html = '播放地址无效';
        } else {
            if (external) {
                frame.setAttribute('sandbox', 'allow-scripts allow-forms' +
                    (address.host !== location.host || address.protocol !== location.protocol ? ' allow-same-origin' : ''));
            }
            frame.setAttribute('allowfullscreen', '');
            frame.setAttribute('allow', 'autoplay; fullscreen');
            frame.setAttribute('scrolling', 'no');
            frame.setAttribute('frameborder', '0');
            frame.width = '100%';
            frame.height = '100%';
            frame.src = address.href;
            this.Html = frame.outerHTML;
        }
        this.Show();
    },

    Play: function () {
        document.write('<style>.MacPlayer{background:#000;color:#f6f6f6;font-size:14px;margin:0;padding:0;position:relative;overflow:hidden;min-height:100px}.MacPlayer table,.MacPlayer #playleft{width:100%;height:100%}.MacPlayer .player-overlay{position:absolute;z-index:99998;display:none}</style>' +
            '<div class="MacPlayer"><iframe class="player-overlay" id="buffer" sandbox="allow-scripts allow-forms" frameborder="0" scrolling="no" width="100%" height="100%"></iframe>' +
            '<iframe class="player-overlay" id="install" sandbox="allow-scripts allow-forms" frameborder="0" scrolling="no" width="100%" height="100%"></iframe>' +
            '<table border="0" cellpadding="0" cellspacing="0"><tr><td id="playleft" valign="top"></td></tr></table></div>');
        var container = document.getElementById('playleft').closest('.MacPlayer');
        container.style.width = this.Width;
        container.style.height = this.Height;
        this.offsetHeight = container.offsetHeight;
        this.offsetWidth = container.offsetWidth;
        if (this.Prestrain) {
            $('#buffer').show();
        }

        // Playback adapters are local files. A catalogue entry must not select an external script.
        if (!this.PlayFrom || /[.\\/]/.test(this.PlayFrom)) {
            this.Html = '播放线路无效';
            this.Show();
            return;
        }
        var adapter = document.createElement('script');
        adapter.src = this.Path + encodeURIComponent(this.PlayFrom) + '.js' + this.Version;
        // Some legacy adapters use document.write, so they must run during parsing.
        document.write(adapter.outerHTML);
    },

    Down: function () {},

    Init: function () {
        var data = player_aaaa;
        var config = MacPlayerConfig;
        this.Status = true;
        this.Parse = '';
        this.Agent = navigator.userAgent.toLowerCase();
        var mobile = /android|mobile|ipod|ios|iphone|ipad/.test(this.Agent);
        this.Width = (mobile ? config.widthmob : config.width) || '100%';
        this.Height = (mobile ? config.heightmob : config.height) || '100%';
        if (!/px|%/.test(this.Width)) { this.Width = '100%'; }
        if (!/px|%/.test(this.Height)) { this.Height = '100%'; }

        this.Prestrain = config.prestrain;
        this.Buffer = config.buffer;
        this.Second = config.second;
        this.Flag = data.flag;
        this.Trysee = data.trysee;
        this.Points = data.points;
        this.Link = decodeURIComponent(data.link);
        this.PlayFrom = data.from;
        this.PlayNote = data.note;
        this.PlayServer = data.server === 'no' ? '' : data.server;
        this.PlayUrl = data.url;
        this.PlayUrlNext = data.url_next;
        if (data.encrypt == '1' || data.encrypt == '2') {
            if (data.encrypt == '2') {
                this.PlayUrl = base64decode(this.PlayUrl);
                this.PlayUrlNext = base64decode(this.PlayUrlNext);
            }
            this.PlayUrl = unescape(this.PlayUrl);
            this.PlayUrlNext = unescape(this.PlayUrlNext);
        }
        this.PlayLinkNext = data.link_next;
        this.PlayLinkPre = data.link_pre;
        this.Id = data.id;
        this.Sid = data.sid;
        this.Nid = data.nid;
        var server = config.server_list[this.PlayServer];
        if (server) { this.PlayServer = server.des; }
        var player = config.player_list[this.PlayFrom];
        if (player && player.ps == '1') {
            this.Parse = player.parse || config.parse;
            this.PlayFrom = 'parse';
        }
        this.Path = maccms.path + '/static/player/';
        var script = document.currentScript;
        this.Version = script ? script.search || (script.src.match(/\?[^#]*/) || [''])[0] : '';
        if (this.Flag === 'down') { this.Down(); } else { this.Play(); }
    }
};
MacPlayer.Init();
